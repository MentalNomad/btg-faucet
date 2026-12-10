<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2025-2026 Tech1k <hello@tech1k.com>
// Modified for the BTG faucet, 2026-11-06. See LICENSE.
declare(strict_types=1);

require __DIR__ . '/../app.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    faucet_json(405, ['status' => 'method_not_allowed']);
}
if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0])) !== 'application/json') {
    faucet_json(415, ['status' => 'unsupported_media_type']);
}
$input = file_get_contents('php://input', length: 4097);
if ($input === false || strlen($input) > 4096) {
    faucet_json(413, ['status' => 'invalid_request']);
}
try {
    $request = json_decode($input, true, 8, JSON_THROW_ON_ERROR);
    if (!is_array($request) || array_diff(array_keys($request), ['network', 'address', 'request_id'])) {
        faucet_json(400, ['status' => 'invalid_request']);
    }
} catch (JsonException) {
    faucet_json(400, ['status' => 'invalid_request']);
}
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
$token = str_starts_with($auth, 'Bearer ') ? substr($auth, 7) : '';
try {
    $result = faucet_submit_request(faucet_config(), $request, $token);
} catch (Throwable) {
    $result = ['status' => 'faucet_unavailable'];
}
faucet_json(faucet_status_code($result['status']), $result);
