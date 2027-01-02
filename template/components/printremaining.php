<?php

use Photobooth\Service\LanguageService;
use Photobooth\Utility\EventSymbolUtility;
use Photobooth\Utility\PrintRemainingPosition;

/**
 * Remaining prints badge, shown on the start and result screens.
 * The including stage may set $printRemainingPosition; otherwise the start
 * screen corner from the print settings is used.
 */
if ($config['print']['show_remaining']) {
    $languageService = LanguageService::getInstance();
    $badgePosition = $printRemainingPosition ?? PrintRemainingPosition::resolve($config);
    echo '
        <div class="print-remaining print-remaining--' . htmlspecialchars($badgePosition, ENT_QUOTES) . ' hidden"
            data-print-remaining
            data-label-prints="' . htmlspecialchars($languageService->translate('print_remaining'), ENT_QUOTES) . '"
            data-label-percent="' . htmlspecialchars($languageService->translate('print_media_level'), ENT_QUOTES) . '"
            aria-live="polite">
            ' . EventSymbolUtility::renderHtml((string) $config['icons']['print']) . '
            <span class="print-remaining__label"></span>
            <span class="print-remaining__value"></span>
        </div>
    ';
}
