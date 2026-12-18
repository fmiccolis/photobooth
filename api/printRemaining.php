<?php

/** @var array $config */

require_once '../lib/boot.php';

use Photobooth\Service\LoggerService;
use Photobooth\Service\PrinterMediaService;
use Photobooth\Service\PrintManagerService;
use Photobooth\Utility\PrinterMediaUtility;

header('Content-Type: application/json');

$limitToRemaining = (bool) $config['print']['limit_to_remaining'];
if (!$config['print']['show_remaining'] && !$limitToRemaining) {
    echo json_encode(['status' => 'disabled']);
    exit();
}

try {
    // The command as api/print.php runs it, with the {printer} placeholder filled in
    $printCommand = PrintManagerService::getPrintCommand(
        (string) $config['print']['printer'],
        (string) $config['commands']['print']
    );
    $remaining = PrinterMediaService::getInstance()->getAvailability(
        $printCommand,
        (int) $config['print']['remaining_capacity'],
        (string) $config['print']['status_command']
    );
} catch (\Throwable $e) {
    // Polled regularly: keep CUPS hiccups out of the error log
    LoggerService::getInstance()->getLogger('main')->debug('Remaining prints unavailable: ' . $e->getMessage());
    $remaining = null;
}

if ($remaining === null) {
    echo json_encode(['status' => 'unavailable']);
    exit();
}

// Show what can still be printed: the printer count lags behind the copies just sent
if ($remaining['available'] !== null) {
    $remaining['value'] = $remaining['available'];
}
$remaining['warning'] = !$remaining['awaiting']
    && PrinterMediaUtility::isLow($remaining, (int) $config['print']['remaining_warning']);
$remaining['max_copies'] = PrinterMediaUtility::maxCopies(
    (int) $config['print']['max_multi'],
    $limitToRemaining ? $remaining['available'] : null
);

echo json_encode(['status' => 'ok'] + $remaining);
exit();
