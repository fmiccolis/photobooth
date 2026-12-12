<?php

/** @var array $config */

require_once '../lib/boot.php';

use Photobooth\Service\LoggerService;
use Photobooth\Service\PrinterMediaService;
use Photobooth\Service\PrintManagerService;

header('Content-Type: application/json');

if (!$config['print']['show_remaining']) {
    echo json_encode(['status' => 'disabled']);
    exit();
}

try {
    // The command as api/print.php runs it, with the {printer} placeholder filled in
    $printCommand = PrintManagerService::getPrintCommand(
        (string) $config['print']['printer'],
        (string) $config['commands']['print']
    );
    $remaining = PrinterMediaService::getInstance()->getRemainingWithFallback(
        $printCommand,
        (int) $config['print']['remaining_capacity']
    );
} catch (\Throwable $e) {
    // Polled regularly: keep CUPS hiccups out of the error log
    LoggerService::getInstance()->getLogger('main')->debug('Remaining prints unavailable: ' . $e->getMessage());
    $remaining = null;
}

echo json_encode($remaining === null ? ['status' => 'unavailable'] : ['status' => 'ok'] + $remaining);
exit();
