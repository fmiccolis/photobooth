<?php

namespace Photobooth\Service;

use Photobooth\Enum\FolderEnum;
use Photobooth\Environment;
use Photobooth\Utility\IppUtility;
use Photobooth\Utility\PrinterMediaUtility;

/**
 * Reads the remaining media of the print queue from the local CUPS server,
 * and keeps a manual counter of the prints sent since the media was replaced.
 */
class PrinterMediaService
{
    private const CUPS_HOST = 'localhost';
    private const CUPS_PORT = 631;
    private const TIMEOUT_SECONDS = 2;

    private const ATTRIBUTES = ['printer-name', 'marker-names', 'marker-levels', 'marker-message'];

    /**
     * Path to the file holding the prints sent since the media was replaced.
     */
    public string $mediaCounter = '';

    /**
     * Path to the file holding the last printer count, the copies it doesn't
     * show yet and whether a media change is awaited (JSON).
     */
    public string $mediaState = '';

    public function __construct()
    {
        $this->mediaCounter = FolderEnum::DATA->absolute() . DIRECTORY_SEPARATOR . 'media.count';
        $this->mediaState = FolderEnum::DATA->absolute() . DIRECTORY_SEPARATOR . 'media.state';
    }

    /**
     * Remaining media plus the prints that can still be sent ("available",
     * null when unknown) and whether a media change is awaited.
     *
     * @return array{type: string, value: int, name: string|null, source: string, available: int|null, awaiting: bool}|null
     */
    public function getAvailability(string $printCommand, int $capacity): ?array
    {
        $remaining = $this->readRemaining($printCommand, $capacity);
        if ($remaining === null) {
            return null;
        }

        /** @var array{available: int|null, awaiting: bool} $availability */
        $availability = $this->updateState(function (array $state) use ($remaining): array {
            $state = $this->applyRemaining($state, $remaining);

            return [$state, [
                'available' => $this->availableFor($state, $remaining),
                // Only a printer count can report the new media; the manual counter restarts at once
                'awaiting' => $state['awaiting'] && $this->isPrinterCount($remaining),
            ]];
        });

        return [
            'type' => $remaining['type'],
            'value' => $remaining['value'],
            'name' => $remaining['name'],
            'source' => $remaining['source'],
            'available' => $availability['available'],
            'awaiting' => $availability['awaiting'],
        ];
    }

    /**
     * Books copies about to be sent to the printer. With $enforce the booking
     * is refused when fewer prints are available: then the available count is
     * returned, otherwise null. Reading and booking happen under one lock, so
     * two print requests can't both take the last prints.
     */
    public function reservePrints(string $printCommand, int $capacity, int $copies, bool $enforce): ?int
    {
        return $this->updateState(function (array $state) use ($printCommand, $capacity, $copies, $enforce): array {
            try {
                $remaining = $this->readRemaining($printCommand, $capacity);
            } catch (\Throwable $e) {
                // Printing must not depend on CUPS answering this query
                $remaining = null;
            }

            $available = null;
            if ($remaining !== null) {
                $state = $this->applyRemaining($state, $remaining);
                $available = $this->availableFor($state, $remaining);
            }
            if ($enforce && $available !== null && $copies > $available) {
                return [$state, $available];
            }

            // The manual counter already counts every print sent
            if ($remaining === null || $remaining['source'] !== 'manual') {
                $state['pending'] += max(0, $copies);
            }

            return [$state, null];
        });
    }

    /**
     * Gives back copies booked for a print that failed.
     */
    public function releasePrints(int $copies): void
    {
        $this->updateState(function (array $state) use ($copies): array {
            $state['pending'] = max(0, $state['pending'] - max(0, $copies));

            return [$state, null];
        });
    }

    /**
     * Called when new media is loaded: restarts the manual counter and, as the
     * printer reports the new media only with the next job, stops limiting
     * copies until then.
     */
    public function markMediaReplaced(): bool
    {
        $reset = $this->resetManualCount();
        $this->updateState(function (array $state): array {
            $state['pending'] = 0;
            $state['awaiting'] = true;

            return [$state, null];
        });

        return $reset;
    }

    /**
     * @return array{type: string, value: int, name: string|null, source: string}|null
     */
    protected function readRemaining(string $printCommand, int $capacity): ?array
    {
        return $this->getRemainingWithFallback($printCommand, $capacity);
    }

    /**
     * @param array{value: int|null, pending: int, awaiting: bool} $state
     * @param array{type: string, value: int, source: string} $remaining
     * @return array{value: int|null, pending: int, awaiting: bool}
     */
    private function applyRemaining(array $state, array $remaining): array
    {
        if (!$this->isPrinterCount($remaining)) {
            return $state;
        }

        return PrinterMediaUtility::reconcileMediaState($state, $remaining['value']);
    }

    /**
     * Whether the printer itself reports a print count, which lags behind the
     * jobs sent and needs reconciling.
     *
     * @param array{type: string, source: string} $remaining
     */
    private function isPrinterCount(array $remaining): bool
    {
        return $remaining['type'] === PrinterMediaUtility::TYPE_PRINTS && $remaining['source'] === 'printer';
    }

    /**
     * @param array{value: int|null, pending: int, awaiting: bool} $state
     * @param array{type: string, value: int, source: string} $remaining
     */
    private function availableFor(array $state, array $remaining): ?int
    {
        if ($remaining['type'] !== PrinterMediaUtility::TYPE_PRINTS) {
            return null;
        }
        if ($remaining['source'] !== 'printer') {
            return $remaining['value'];
        }

        return PrinterMediaUtility::availablePrints($remaining['value'], $state);
    }

    /**
     * Runs $update on the media state under an exclusive lock and stores the
     * state it returns. $update returns [new state, result].
     *
     * @param callable(array{value: int|null, pending: int, awaiting: bool}): array{0: array{value: int|null, pending: int, awaiting: bool}, 1: mixed} $update
     */
    private function updateState(callable $update): mixed
    {
        $handle = @fopen($this->mediaState, 'c+');
        if ($handle === false) {
            // Without the state file nothing is pending and nothing is awaited
            [, $result] = $update(PrinterMediaUtility::emptyMediaState());

            return $result;
        }

        flock($handle, LOCK_EX);
        try {
            $stored = json_decode((string) stream_get_contents($handle), true);
            $state = PrinterMediaUtility::emptyMediaState();
            if (is_array($stored)) {
                $state['value'] = is_int($stored['value'] ?? null) ? $stored['value'] : null;
                $state['pending'] = max(0, (int) ($stored['pending'] ?? 0));
                $state['awaiting'] = ($stored['awaiting'] ?? false) === true;
            }

            [$state, $result] = $update($state);

            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode($state));
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        return $result;
    }

    /**
     * Remaining media as reported by CUPS, or from the manual counter when the
     * printer reports nothing and a media capacity is configured.
     *
     * @return array{type: string, value: int, name: string|null, source: string}|null
     */
    public function getRemainingWithFallback(string $printCommand, int $capacity): ?array
    {
        $error = null;
        try {
            $remaining = $this->getRemaining($printCommand);
            if ($remaining !== null) {
                return $remaining + ['source' => 'printer'];
            }
        } catch (\RuntimeException $e) {
            $error = $e;
        }

        $manual = PrinterMediaUtility::fromManualCounter($capacity, $this->getManualCount());
        if ($manual !== null) {
            return $manual + ['source' => 'manual'];
        }
        if ($error !== null) {
            throw $error;
        }

        return null;
    }

    /**
     * Prints sent since the media was last replaced.
     */
    public function getManualCount(): int
    {
        if (!is_file($this->mediaCounter)) {
            return 0;
        }

        return max(0, (int) file_get_contents($this->mediaCounter));
    }

    public function addManualPrints(int $prints): bool
    {
        $handle = @fopen($this->mediaCounter, 'c+');
        if ($handle === false) {
            return false;
        }
        flock($handle, LOCK_EX);
        $count = max(0, (int) stream_get_contents($handle)) + max(0, $prints);
        ftruncate($handle, 0);
        rewind($handle);
        $written = fwrite($handle, (string) $count) !== false;
        flock($handle, LOCK_UN);
        fclose($handle);

        return $written;
    }

    /**
     * Called when new media is loaded.
     */
    public function resetManualCount(): bool
    {
        return !is_file($this->mediaCounter) || unlink($this->mediaCounter);
    }

    /**
     * Returns null when the printer reports no usable media level.
     *
     * @return array{type: string, value: int, name: string|null}|null
     * @throws \RuntimeException when CUPS can't be queried
     */
    public function getRemaining(string $printCommand): ?array
    {
        if (!Environment::isLinux()) {
            return null;
        }

        // Without -d/-P in the print command, lp prints to the CUPS default destination
        $printer = PrinterMediaUtility::printerFromCommand($printCommand);
        if ($printer === null) {
            $path = '/';
            $printerUri = null;
        } else {
            $path = '/printers/' . rawurlencode($printer);
            $printerUri = 'ipp://' . self::CUPS_HOST . $path;
        }

        $request = IppUtility::buildPrinterAttributesRequest($printerUri, self::ATTRIBUTES);
        $response = IppUtility::parseResponse($this->post($path, $request));
        if ($response['status'] >= 0x0100) {
            throw new \RuntimeException(sprintf('CUPS answered with IPP status 0x%04x for %s', $response['status'], $printer ?? 'the default printer'));
        }

        return PrinterMediaUtility::fromMarkers($response['attributes']);
    }

    private function post(string $path, string $payload): string
    {
        $socket = @stream_socket_client('tcp://' . self::CUPS_HOST . ':' . self::CUPS_PORT, $errorCode, $errorMessage, self::TIMEOUT_SECONDS);
        if ($socket === false) {
            throw new \RuntimeException('Cannot connect to CUPS: ' . $errorMessage);
        }
        stream_set_timeout($socket, self::TIMEOUT_SECONDS);

        // HTTP/1.0 keeps CUPS from answering with a chunked body
        $request = 'POST ' . $path . " HTTP/1.0\r\n"
            . 'Host: ' . self::CUPS_HOST . "\r\n"
            . "Content-Type: application/ipp\r\n"
            . 'Content-Length: ' . strlen($payload) . "\r\n\r\n"
            . $payload;
        fwrite($socket, $request);
        $response = stream_get_contents($socket);
        $timedOut = stream_get_meta_data($socket)['timed_out'];
        fclose($socket);

        if (!is_string($response) || $timedOut) {
            throw new \RuntimeException('No answer from CUPS');
        }
        if (!preg_match('#^HTTP/\d\.\d (\d{3})#', $response, $matches) || $matches[1] !== '200') {
            throw new \RuntimeException('Unexpected HTTP answer from CUPS: ' . strtok($response, "\r\n"));
        }
        $headerEnd = strpos($response, "\r\n\r\n");
        if ($headerEnd === false) {
            throw new \RuntimeException('Malformed HTTP answer from CUPS');
        }

        return substr($response, $headerEnd + 4);
    }

    public static function getInstance(): self
    {
        if (!isset($GLOBALS[self::class])) {
            $GLOBALS[self::class] = new self();
        }

        return $GLOBALS[self::class];
    }
}
