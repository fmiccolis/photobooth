<?php

use Photobooth\Service\LanguageService;
use Photobooth\Utility\PrintRemainingPosition;

if ($config['print']['show_remaining']) {
    $languageService = LanguageService::getInstance();
    echo '
        <div class="print-remaining print-remaining--' . PrintRemainingPosition::resolve($config) . ' hidden"
            data-print-remaining
            data-label-prints="' . htmlspecialchars($languageService->translate('print_remaining'), ENT_QUOTES) . '"
            data-label-percent="' . htmlspecialchars($languageService->translate('print_media_level'), ENT_QUOTES) . '"
            aria-live="polite">
            <i class="' . $config['icons']['print'] . '" aria-hidden="true"></i>
            <span class="print-remaining__label"></span>
            <span class="print-remaining__value"></span>
        </div>
    ';
}
