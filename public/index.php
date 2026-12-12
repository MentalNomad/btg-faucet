<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2025-2026 Tech1k <hello@tech1k.com>
// Core-family claim form adapted for BTG, 2026-11-06. Receipt display updated 2026-12-11. See LICENSE.
declare(strict_types=1);

require __DIR__ . '/../app.php';
faucet_headers();
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method !== 'GET' && $method !== 'POST') {
    header('Allow: GET, POST');
    http_response_code(405);
    exit;
}
function escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function form_value(string $key): string
{
    return is_string($_POST[$key] ?? null) ? substr($_POST[$key], 0, 120) : '';
}

$network = '';
$label = 'BTG faucet';
$sats = null;
$address = form_value('address');
$selected = form_value('network');
$requestId = form_value('request_id');
if (!preg_match('/\A[0-9a-f]{32}\z/', $requestId)) {
    $requestId = bin2hex(random_bytes(16));
}
$result = [];
$ready = false;
$health = [];
try {
    $config = faucet_config();
    $network = $config['profile'];
    $label = $config['network_label'];
    $sats = $config['amount_sats'];
    if ($method === 'POST') {
        $result = faucet_submit_request($config, $_POST, form_value('access_code'));
        http_response_code(faucet_status_code($result['status']));
    }
    $health = faucet_service($config)->health();
    $ready = $health['ready'];
    if ($method === 'GET' && !$ready) {
        http_response_code(503);
    }
} catch (Throwable) {
    if ($result === []) {
        $result = ['status' => 'faucet_unavailable'];
        http_response_code(503);
    }
}

$status = $result['status'] ?? $health['claim_limit'] ?? '';
$pending = $status === 'send_pending';
$failed = isset($result['claim_id']) && in_array($status, ['send_failed', 'faucet_unavailable'], true);
// A typo during a receipt check must not strand the original ID when new claims are paused.
$retry = $pending || ($method === 'POST' && $requestId === form_value('request_id') &&
    in_array($status, ['access_denied', 'invalid_request', 'invalid_address', 'wrong_network', 'request_conflict'], true));
$button = $pending ? 'Check payout' : ($retry ? 'Retry' : 'Claim BTG');
$sats = $result['amount_sats'] ?? $sats;
$message = match ($status) {
    'ok' => 'Payout submitted to BTG Core.',
    'send_pending' => $config['enabled']
        ? 'Payout pending. Submit this same form again to check its status.'
        : 'Payout pending. Processing is paused. You can check the existing receipt.',
    'invalid_address' => 'Enter an address accepted on this network.',
    'wrong_network' => 'Select the network shown on this instance.',
    'invalid_request' => 'Check the address and submit again.',
    'access_denied' => 'The access code was not accepted.',
    'request_conflict' => 'This request ID already belongs to another claim.',
    'rate_limited' => 'This address or client is in its cooldown period.',
    'daily_cap' => 'This instance has reached its claim limit for the current window.',
    'budget_exhausted' => 'This instance has reached its payout budget.',
    '' => '',
    default => $failed ? 'This claim failed before broadcast. No payment was sent.'
                       : 'Claims are currently unavailable on this instance.',
};
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= escape($label) ?> · Local faucet</title>
    <link rel="stylesheet" href="/assets/style.css">
</head>
<body>
    <nav class="navbar"><a class="brand-name" href="/">BTG faucet</a></nav>
    <main id="main" class="filled">
        <section class="card">
            <h1><?= escape($label) ?></h1>
            <?php if ($sats !== null): ?>
                <p><?= isset($result['claim_id']) ? 'Claim amount' : 'Amount per claim' ?>
                    <strong><?= sprintf('%d.%08d BTG', intdiv($sats, 100000000), $sats % 100000000) ?></strong></p>
            <?php endif; ?>
            <?php if ($message !== ''): ?>
                <p role="status"><strong><?= escape($message) ?></strong></p>
            <?php elseif (!$ready): ?>
                <p role="status">Claims are currently unavailable on this instance.</p>
            <?php endif; ?>
            <?php if (isset($result['txid'])): ?>
                <p>Transaction ID <code class="mono"><?= escape($result['txid']) ?></code></p>
            <?php endif; ?>
            <?php if ($status === 'ok' || $failed): ?>
                <p><a href="/">Start a new claim</a></p>
            <?php elseif ($network !== ''): ?>
                <form method="post" action="/">
                    <input type="hidden" name="request_id" value="<?= escape($requestId) ?>">
                    <p>
                        <label for="network">Network</label>
                        <select id="network" name="network" required>
                            <option value="">Choose the network</option>
                            <option value="<?= escape($network) ?>" <?= $selected === $network ? 'selected' : '' ?>><?= escape($label) ?></option>
                        </select>
                    </p>
                    <p>Testnet v3 and NoteNet share legacy address prefixes. Select the network you intend to receive funds on.</p>
                    <p>
                        <label for="address">Payout address</label>
                        <input class="forminput" type="text" id="address" name="address"
                            value="<?= escape($address) ?>" maxlength="120" autocomplete="off" spellcheck="false" required>
                    </p>
                    <p>
                        <label for="access-code">Instance access code</label>
                        <input class="forminput" type="password" id="access-code" name="access_code"
                            maxlength="64" autocomplete="off" required>
                    </p>
                    <button class="formbtn" type="submit" <?= $ready || $retry ? '' : 'disabled' ?>><?= $button ?></button>
                </form>
            <?php endif; ?>
        </section>
        <footer>
            <p>Adapted from CypherFaucet by <a href="https://tech1k.com">Tech1k</a>.
                <a href="/source.tar.gz">Corresponding source (AGPL)</a></p>
        </footer>
    </main>
</body>
</html>
