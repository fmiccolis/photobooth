<?php

/** @var array $config */

use Photobooth\Service\LanguageService;
use Photobooth\Utility\QrCodeUtility;

require_once '../lib/boot.php';

if (isset($_GET['wifi']) && $_GET['wifi'] === '1') {
    $languageService = LanguageService::getInstance();
    if (
        empty($config['qr']['enabled'])
        || empty($config['qr']['multi_step'])
        || empty($config['qr']['wifi_qr'])
    ) {
        http_response_code(403);
        echo $languageService->translate('qr_wifi_disabled');
        exit();
    }
    $ssid = trim((string)($config['webserver']['ssid'] ?? ''));
    if ($ssid === '') {
        http_response_code(400);
        echo $languageService->translate('qr_wifi_no_ssid');
        exit();
    }
    try {
        $payload = QrCodeUtility::buildWifiPayload($ssid, (string)($config['qr']['wifi_password'] ?? ''));
        $result = QrCodeUtility::create($payload);
        header('Cache-Control: no-store');
        header('Content-Type: ' . $result->getMimeType());
        echo $result->getString();
    } catch (\InvalidArgumentException $e) {
        http_response_code(400);
        echo $languageService->translate('qr_wifi_invalid_chars');
    } catch (\Exception $e) {
        http_response_code(500);
        echo $languageService->translate('qr_wifi_error');
        if ($config['dev']['loglevel'] > 1) {
            echo $e->getMessage();
        }
    }
    exit();
}

$filename = (isset($_GET['filename']) && $_GET['filename']) != '' ? $_GET['filename'] : false;
if ($filename) {
    $filename = basename((string)$filename);
    if ($filename === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $filename)) {
        http_response_code(400);
        echo 'Invalid filename.';
        exit();
    }
    // Video processing keeps videos, GIFs, collages and extracted frames local.
    $videoOutput = preg_match('/\.(?:(?:gif|mp4|mov|webm)|mp4-(?:collage|[0-9]{2})\.jpg)$/iD', $filename) === 1;
    $url = QrCodeUtility::getUrl($config, $filename, !$videoOutput);
    try {
        $result = QrCodeUtility::create($url);
        header('Content-Type: ' . $result->getMimeType());
        echo $result->getString();
    } catch (\Exception $e) {
        http_response_code(500);
        echo 'Error generating QR Code.';
        if ($config['dev']['loglevel'] > 1) {
            echo $e->getMessage();
        }
    }

} else {
    http_response_code(400);
    echo 'No filename defined.';
}
exit();
