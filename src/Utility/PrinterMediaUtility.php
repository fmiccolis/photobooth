<?php

namespace Photobooth\Utility;

/**
 * Turns the CUPS marker attributes of a printer, or the manual media counter,
 * into a remaining media value.
 *
 * @phpstan-type MediaState array{value: int|null, pending: int, awaiting: bool, direct: int|null, directBase: int|null, checkedAt: int, bookedAt: int, directFailing: bool}
 */
final class PrinterMediaUtility
{
    public const TYPE_PRINTS = 'prints';
    public const TYPE_PERCENT = 'percent';

    /**
     * Gutenprint dye-sub backends write e.g. "357 native prints remaining on 6x4 media".
     */
    private const PRINTS_PATTERN = '/(\d+)\s+(?:native\s+)?prints?\s+remaining/i';

    /**
     * Answers of a printer status command, most specific first: the Gutenprint
     * DNP backend run on its own with -s ("Native Prints Remaining on Media: 357",
     * not "Native Prints Available on New Media"), the CUPS marker wording, or a
     * line holding just the number, as a custom script may print.
     */
    private const STATUS_PATTERNS = [
        '/Native Prints Remaining on Media:\s*(-?\d+)/i',
        self::PRINTS_PATTERN,
        '/^\s*(\d+)\s*$/m',
    ];

    /**
     * Prefers an absolute print count from marker-message, then falls back to the
     * lowest marker level in percent. Negative levels mean unknown or unavailable.
     *
     * @param array<string, array<int, mixed>> $attributes
     * @return array{type: string, value: int, name: string|null}|null
     */
    public static function fromMarkers(array $attributes): ?array
    {
        $message = implode(' ', array_filter($attributes['marker-message'] ?? [], 'is_string'));
        if (preg_match(self::PRINTS_PATTERN, $message, $matches)) {
            return [
                'type' => self::TYPE_PRINTS,
                'value' => (int) $matches[1],
                'name' => null,
            ];
        }

        $levels = $attributes['marker-levels'] ?? [];
        $names = $attributes['marker-names'] ?? [];
        $lowest = null;
        foreach ($levels as $index => $level) {
            if (!is_int($level) || $level < 0 || $level > 100) {
                continue;
            }
            if ($lowest === null || $level < $lowest['value']) {
                $name = $names[$index] ?? null;
                $lowest = [
                    'type' => self::TYPE_PERCENT,
                    'value' => $level,
                    'name' => is_string($name) && $name !== '' ? $name : null,
                ];
            }
        }

        return $lowest;
    }

    /**
     * Remaining prints from the manual counter, for printers that report nothing.
     * Returns null when no media capacity is configured.
     *
     * @return array{type: string, value: int, name: string|null}|null
     */
    public static function fromManualCounter(int $capacity, int $printed): ?array
    {
        if ($capacity <= 0) {
            return null;
        }

        return [
            'type' => self::TYPE_PRINTS,
            'value' => max(0, $capacity - $printed),
            'name' => null,
        ];
    }

    /**
     * Whether the remaining prints reached the warning threshold. Only print
     * counts are compared: a threshold in prints means nothing for a level in
     * percent. A threshold of 0 turns the warning off.
     *
     * @param array{type: string, value: int} $remaining
     */
    public static function isLow(array $remaining, int $threshold): bool
    {
        if ($threshold <= 0 || $remaining['type'] !== self::TYPE_PRINTS) {
            return false;
        }

        return $remaining['value'] <= $threshold;
    }

    /**
     * Remaining prints from the output of a printer status command, or null
     * when the output holds no count (printer missing, no media, unknown format).
     */
    public static function fromStatusOutput(string $output): ?int
    {
        foreach (self::STATUS_PATTERNS as $pattern) {
            if (preg_match($pattern, $output, $matches)) {
                $value = (int) $matches[1];

                return $value >= 0 ? $value : null;
            }
        }

        return null;
    }

    /**
     * Empty media state: nothing known yet.
     *
     * "direct" is a count read straight from the printer and "directBase" the
     * count CUPS reported at that moment; "checkedAt" is when the printer was
     * last asked, "bookedAt" when copies were last booked for a print, and
     * "directFailing" whether the last attempt to ask the printer failed.
     *
     * @return MediaState
     */
    public static function emptyMediaState(): array
    {
        return [
            'value' => null,
            'pending' => 0,
            'awaiting' => false,
            'direct' => null,
            'directBase' => null,
            'checkedAt' => 0,
            'bookedAt' => 0,
            'directFailing' => false,
        ];
    }

    /**
     * Updates the media state with the print count CUPS reports. CUPS learns
     * the count only while printing, so a count read straight from the printer
     * since then wins as long as CUPS still reports what it reported at that
     * moment. Once CUPS reports something else, a job has run and CUPS is up
     * to date again.
     *
     * @param MediaState $state
     * @return MediaState
     */
    public static function applyCupsCount(array $state, int $cupsValue): array
    {
        if ($state['direct'] !== null) {
            if ($cupsValue === $state['directBase']) {
                return self::reconcileMediaState($state, $state['direct']);
            }
            $state['direct'] = null;
            $state['directBase'] = null;
        }

        return self::reconcileMediaState($state, $cupsValue);
    }

    /**
     * Updates the media state with a count read straight from the printer
     * while no job was printing or queued: nothing sent is still waiting to be
     * printed, and new media counts at once, without waiting for a job.
     *
     * @param MediaState $state
     * @return MediaState
     */
    public static function applyDirectCount(array $state, int $direct, int $cupsValue): array
    {
        $state['value'] = $direct;
        $state['pending'] = 0;
        $state['awaiting'] = false;
        $state['direct'] = $direct;
        $state['directBase'] = $cupsValue;

        return $state;
    }

    /**
     * Updates the media state with a print count just read from the printer.
     *
     * "pending" are copies Photobooth sent that the printer count doesn't show
     * yet: drivers update the count during or after printing, not when the job
     * is queued. Every drop of the printer count settles that many pending
     * copies, whatever the driver timing. A higher count means new media was
     * loaded: nothing is pending any more and an awaited media change is done.
     *
     * @param MediaState $state
     * @return MediaState
     */
    public static function reconcileMediaState(array $state, int $value): array
    {
        $previous = $state['value'];
        if ($previous !== null && $value < $previous) {
            $state['pending'] = max(0, $state['pending'] - ($previous - $value));
        } elseif ($previous !== null && $value > $previous) {
            $state['pending'] = 0;
            $state['awaiting'] = false;
        }
        $state['value'] = $value;

        return $state;
    }

    /**
     * Prints that can still be sent: the printer count minus the copies it
     * doesn't show yet. Null while a media change is awaited, because the
     * printer reports the new media only with the next job.
     *
     * @param MediaState $state
     */
    public static function availablePrints(int $value, array $state): ?int
    {
        if ($state['awaiting']) {
            return null;
        }

        return max(0, $value - $state['pending']);
    }

    /**
     * The most copies one print job may ask for: the configured maximum,
     * lowered to the available prints when those are known.
     */
    public static function maxCopies(int $maxMulti, ?int $available): int
    {
        $maxMulti = max(1, $maxMulti);

        return $available === null ? $maxMulti : max(0, min($maxMulti, $available));
    }

    /**
     * Extracts the destination from an lp/lpr print command ("lp -d NAME ..." or
     * "lpr -P NAME ..."). Returns null when the command uses the default printer.
     */
    public static function printerFromCommand(string $command): ?string
    {
        // lp uses -d for the destination (its -P is a page list), lpr uses -P
        if (preg_match('/(?:^|[\s;&|])lpr\s/', $command)) {
            $option = 'P';
        } elseif (preg_match('/(?:^|[\s;&|])lp\s/', $command)) {
            $option = 'd';
        } else {
            return null;
        }

        if (preg_match('/(?:^|\s)-' . $option . '\s*([\'"]?)([^\s\'"]+)\1/', $command, $matches)) {
            return $matches[2];
        }

        return null;
    }
}
