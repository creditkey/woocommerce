<?php

declare(strict_types=1);

header('Content-Type: application/json');
$curl = curl_version();
$os = parse_ini_file('/etc/os-release') ?: [];
echo json_encode([
    'sapi' => PHP_SAPI,
    'php' => PHP_VERSION,
    'os' => $os['PRETTY_NAME'] ?? null,
    'curl' => $curl['version'],
    'curl_ssl' => $curl['ssl_version'] ?? null,
    'curl_libz' => $curl['libz_version'] ?? null,
    'curl_brotli' => $curl['brotli_version'] ?? null,
    'session_serialize_handler' => ini_get('session.serialize_handler'),
    'session_upload_progress_enabled' => ini_get('session.upload_progress.enabled'),
], JSON_THROW_ON_ERROR);
