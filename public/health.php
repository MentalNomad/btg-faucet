<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

require __DIR__ . '/../app.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    faucet_json(405, ['status' => 'method_not_allowed']);
}
try {
    $config = faucet_config();
    $health = faucet_service($config)->health();
} catch (Throwable) {
    $health = ['ready' => false, 'status' => 'faucet_unavailable'];
}
faucet_json($health['ready'] ? 200 : 503, $health);
