<?php

namespace Photobooth\Utility;

/**
 * Picks the start page corner for the remaining prints badge, avoiding
 * corners already used by the logo, the start page text, the fork badge or
 * the start screen QR code.
 */
final class PrintRemainingPosition
{
    public const POSITIONS = ['top-left', 'top-right', 'bottom-left', 'bottom-right'];

    private const DEFAULT_POSITION = 'bottom-left';

    private const TEXT_CORNERS = [
        'left-top' => 'top-left',
        'right-top' => 'top-right',
        'left-bottom' => 'bottom-left',
        'right-bottom' => 'bottom-right',
    ];

    /**
     * @return string[]
     */
    public static function occupiedCorners(array $config): array
    {
        $occupied = [];

        if (!empty($config['logo']['enabled'])) {
            $logoCorner = str_replace('_', '-', (string) ($config['logo']['position'] ?? ''));
            if (in_array($logoCorner, self::POSITIONS, true)) {
                $occupied[] = $logoCorner;
            }
        }

        $isTextVisible = !empty($config['event']['enabled'])
            || !empty($config['start_screen']['title_visible'])
            || !empty($config['start_screen']['subtitle_visible']);
        if ($isTextVisible) {
            $textPosition = StartpageTextPosition::resolve(
                $config['ui']['startpage_text_position'] ?? null,
                $config['logo']['position'] ?? null,
                $config['logo']['enabled'] ?? null
            );
            if (isset(self::TEXT_CORNERS[$textPosition])) {
                $occupied[] = self::TEXT_CORNERS[$textPosition];
            }
        }

        if (!empty($config['ui']['show_fork'])) {
            $occupied[] = 'top-right';
        }

        // Same condition as template/components/start.qr.php
        if (!empty($config['start_screen']['qr_visible']) && trim((string) ($config['start_screen']['qr_url'] ?? '')) !== '') {
            $qrCorner = str_replace('_', '-', (string) ($config['start_screen']['qr_position'] ?? 'top_right'));
            if (in_array($qrCorner, self::POSITIONS, true)) {
                $occupied[] = $qrCorner;
            }
        }

        return array_values(array_unique($occupied));
    }

    /**
     * Returns the configured corner, or the nearest free one if it is taken.
     * When every corner is taken the configured one is kept.
     */
    public static function resolve(array $config): string
    {
        $position = $config['print']['remaining_position'] ?? self::DEFAULT_POSITION;
        if (!in_array($position, self::POSITIONS, true)) {
            $position = self::DEFAULT_POSITION;
        }

        $occupied = self::occupiedCorners($config);
        foreach (self::candidates($position) as $candidate) {
            if (!in_array($candidate, $occupied, true)) {
                return $candidate;
            }
        }

        return $position;
    }

    /**
     * The corner itself, then the other corner on the same edge, then the
     * corner above or below it, then the opposite one.
     *
     * @return string[]
     */
    private static function candidates(string $position): array
    {
        [$vertical, $horizontal] = explode('-', $position);
        $otherVertical = $vertical === 'top' ? 'bottom' : 'top';
        $otherHorizontal = $horizontal === 'left' ? 'right' : 'left';

        return [
            $position,
            $vertical . '-' . $otherHorizontal,
            $otherVertical . '-' . $horizontal,
            $otherVertical . '-' . $otherHorizontal,
        ];
    }
}
