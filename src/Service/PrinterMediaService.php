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

    public function __construct()
    {
        $this->mediaCounter = FolderEnum::DATA->absolute() . DIRECTORY_SEPARATOR . 'media.count';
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
