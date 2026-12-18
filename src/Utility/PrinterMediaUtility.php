<?php

namespace Photobooth\Utility;

/**
 * Turns the CUPS marker attributes of a printer, or the manual media counter,
 * into a remaining media value.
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
