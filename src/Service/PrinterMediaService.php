<?php

namespace Photobooth\Service;

use Photobooth\Enum\FolderEnum;
use Photobooth\Environment;
use Photobooth\Utility\IppUtility;
use Photobooth\Utility\PrinterMediaUtility;

/**
 * Reads the remaining media of the print queue from the local CUPS server,
 * and keeps a manual counter of the prints sent since the media was replaced.
 *
 * @phpstan-import-type MediaState from PrinterMediaUtility
 * @phpstan-type Remaining array{type: string, value: int, name: string|null, source: string}
 */
class PrinterMediaService
{
    private const CUPS_HOST = 'localhost';
    private const CUPS_PORT = 631;
    private const TIMEOUT_SECONDS = 2;

    private const ATTRIBUTES = ['printer-name', 'marker-names', 'marker-levels', 'marker-message'];
    private const QUEUE_ATTRIBUTES = ['printer-state', 'queued-job-count'];
    private const PRINTER_STATE_IDLE = 3;

    /**
     * How often the printer may be asked directly while printing is blocked,
     * and how long its answer may take.
     */
    private const DIRECT_INTERVAL_SECONDS = 15;
    private const DIRECT_TIMEOUT_SECONDS = 5;
    private const BOOKING_GRACE_SECONDS = 30;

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
     * With a $statusCommand, a printer blocked at zero prints (or awaiting new
     * media) is asked directly while no job is printing, so new media unlocks
     * printing without waiting for a job. Without it nothing changes.
     *
     * @return array{type: string, value: int, name: string|null, source: string, available: int|null, awaiting: bool}|null
     */
    public function getAvailability(string $printCommand, int $capacity, string $statusCommand = ''): ?array
    {
        $remaining = $this->readRemaining($printCommand, $capacity);
        if ($remaining === null) {
            return null;
        }

        $now = time();
        /** @var array{value: int, available: int|null, awaiting: bool} $availability */
        $availability = $this->updateState(function (array $state) use ($printCommand, $remaining, $statusCommand, $now): array {
            $state = $this->applyRemaining($state, $remaining);
            $availability = $this->describe($state, $remaining);

            // Blocked: the printer may hold new media that CUPS learns of only with the next job
            $check = trim($statusCommand) !== ''
                && $this->isPrinterCount($remaining)
                && ($availability['available'] === 0 || $availability['awaiting'])
                && $now - $state['checkedAt'] >= self::DIRECT_INTERVAL_SECONDS
                // A print just booked may still be on its way to CUPS, which doesn't list it yet
                && $now - $state['bookedAt'] >= self::BOOKING_GRACE_SECONDS;
            if (!$check) {
                return [$state, $availability];
            }

            // Asked while holding the lock: print.php books its copies under the same
            // lock, so no job reaches the printer while the status command uses it
            $state['checkedAt'] = $now;
            $direct = $this->readDirectCount($printCommand, $statusCommand, $state['directFailing']);
            if ($direct !== null) {
                $state = PrinterMediaUtility::applyDirectCount($state, $direct, $remaining['value']);
                $availability = $this->describe($state, $remaining);
            }

            return [$state, $availability];
        });

        return [
            'type' => $remaining['type'],
            'value' => $availability['value'],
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
            $state['bookedAt'] = time();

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
            // An older direct reading doesn't know the new media; ask again at once
            $state['direct'] = null;
            $state['directBase'] = null;
            $state['checkedAt'] = 0;

            return [$state, null];
        });

        return $reset;
    }

    /**
     * @return Remaining|null
     */
    protected function readRemaining(string $printCommand, int $capacity): ?array
    {
        return $this->getRemainingWithFallback($printCommand, $capacity);
    }

    /**
     * Whether CUPS is neither printing nor holding jobs for the printer: only
     * then may the status command open the printer, and only then the printer
     * count includes every copy sent.
     *
     * @throws \RuntimeException when CUPS can't be queried
     */
    protected function isPrinterIdle(string $printCommand): bool
    {
        if (!Environment::isLinux()) {
            return false;
        }

        $attributes = $this->queryPrinter($printCommand, self::QUEUE_ATTRIBUTES);

        return ($attributes['printer-state'][0] ?? null) === self::PRINTER_STATE_IDLE
            && ($attributes['queued-job-count'][0] ?? null) === 0;
    }

    /**
     * Runs the printer status command and returns what it wrote to stdout and
     * stderr (Gutenprint backends write their answers to stderr).
     *
     * @throws \RuntimeException when the command can't run or takes too long
     */
    protected function runStatusCommand(string $command): string
    {
        $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException('Cannot run the printer status command');
        }
        fclose($pipes[0]);
        $open = [$pipes[1], $pipes[2]];
        foreach ($open as $pipe) {
            stream_set_blocking($pipe, false);
        }

        $output = '';
        $deadline = microtime(true) + self::DIRECT_TIMEOUT_SECONDS;
        $timedOut = false;
        while ($open !== []) {
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                $timedOut = true;
                break;
            }
            $read = $open;
            $write = null;
            $except = null;
            if (stream_select($read, $write, $except, 0, (int) min(200000, $left * 1000000)) === false) {
                break;
            }
            foreach ($read as $pipe) {
                $chunk = fread($pipe, 8192);
                if (is_string($chunk) && $chunk !== '') {
                    $output .= $chunk;
                } elseif (feof($pipe)) {
                    $open = array_values(array_filter($open, static fn ($open) => $open !== $pipe));
                }
            }
        }

        foreach ([$pipes[1], $pipes[2]] as $pipe) {
            fclose($pipe);
        }
        if ($timedOut) {
            proc_terminate($process);
        }
        proc_close($process);
        if ($timedOut) {
            throw new \RuntimeException('The printer status command took more than ' . self::DIRECT_TIMEOUT_SECONDS . ' seconds');
        }

        return $output;
    }

    protected function log(string $message): void
    {
        LoggerService::getInstance()->getLogger('main')->warning($message);
    }

    /**
     * Prints left as the printer itself reports them, or null when it can't
     * be asked now (a job is printing or queued) or gives no count. $failing
     * tells whether the last attempt failed too: a failure is logged once, not
     * every 15 seconds for as long as printing stays blocked.
     */
    private function readDirectCount(string $printCommand, string $statusCommand, bool &$failing): ?int
    {
        try {
            if (!$this->isPrinterIdle($printCommand)) {
                return null;
            }
            $output = $this->runStatusCommand($statusCommand);
            $count = PrinterMediaUtility::fromStatusOutput($output);
            if ($count === null) {
                throw new \RuntimeException('no remaining prints in its output: ' . substr(trim($output), 0, 500));
            }
        } catch (\Throwable $e) {
            if (!$failing) {
                $this->log('Printer status command failed, ' . $e->getMessage());
            }
            $failing = true;

            return null;
        }
        $failing = false;

        return $count;
    }

    /**
     * @param MediaState $state
     * @param Remaining $remaining
     * @return MediaState
     */
    private function applyRemaining(array $state, array $remaining): array
    {
        if (!$this->isPrinterCount($remaining)) {
            return $state;
        }

        return PrinterMediaUtility::applyCupsCount($state, $remaining['value']);
    }

    /**
     * What the guest can see and print now.
     *
     * @param MediaState $state
     * @param Remaining $remaining
     * @return array{value: int, available: int|null, awaiting: bool}
     */
    private function describe(array $state, array $remaining): array
    {
        $isPrinterCount = $this->isPrinterCount($remaining);

        return [
            // A count read straight from the printer is newer than the CUPS one
            'value' => $isPrinterCount ? ($state['value'] ?? $remaining['value']) : $remaining['value'],
            'available' => $this->availableFor($state, $remaining),
            // Only a printer count can report the new media; the manual counter restarts at once
            'awaiting' => $state['awaiting'] && $isPrinterCount,
        ];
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
     * @param MediaState $state
     * @param Remaining $remaining
     */
    private function availableFor(array $state, array $remaining): ?int
    {
        if ($remaining['type'] !== PrinterMediaUtility::TYPE_PRINTS) {
            return null;
        }
        if ($remaining['source'] !== 'printer') {
            return $remaining['value'];
        }

        return PrinterMediaUtility::availablePrints($state['value'] ?? $remaining['value'], $state);
    }

    /**
     * Runs $update on the media state under an exclusive lock and stores the
     * state it returns. $update returns [new state, result].
     *
     * @param callable(MediaState): array{0: MediaState, 1: mixed} $update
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
                $state['direct'] = is_int($stored['direct'] ?? null) ? $stored['direct'] : null;
                $state['directBase'] = is_int($stored['directBase'] ?? null) ? $stored['directBase'] : null;
                $state['checkedAt'] = max(0, (int) ($stored['checkedAt'] ?? 0));
                $state['bookedAt'] = max(0, (int) ($stored['bookedAt'] ?? 0));
                $state['directFailing'] = ($stored['directFailing'] ?? false) === true;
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

        return PrinterMediaUtility::fromMarkers($this->queryPrinter($printCommand, self::ATTRIBUTES));
    }

    /**
     * Printer attributes from CUPS for the queue the print command prints to.
     *
     * @param string[] $attributes
     * @return array<string, array<int, mixed>>
     * @throws \RuntimeException when CUPS can't be queried
     */
    private function queryPrinter(string $printCommand, array $attributes): array
    {
        // Without -d/-P in the print command, lp prints to the CUPS default destination
        $printer = PrinterMediaUtility::printerFromCommand($printCommand);
        if ($printer === null) {
            $path = '/';
            $printerUri = null;
        } else {
            $path = '/printers/' . rawurlencode($printer);
            $printerUri = 'ipp://' . self::CUPS_HOST . $path;
        }

        $request = IppUtility::buildPrinterAttributesRequest($printerUri, $attributes);
        $response = IppUtility::parseResponse($this->post($path, $request));
        if ($response['status'] >= 0x0100) {
            throw new \RuntimeException(sprintf('CUPS answered with IPP status 0x%04x for %s', $response['status'], $printer ?? 'the default printer'));
        }

        return $response['attributes'];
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
