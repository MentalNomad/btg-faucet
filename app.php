<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

require_once __DIR__ . '/faucet_lib.php';

function faucet_config(): array
{
    $path = realpath((string)getenv('FAUCET_CONFIG'));
    $local = realpath(__DIR__ . '/.local');
    if ($path === false || $local === false || !is_file($path) ||
        stripos($path, $local . DIRECTORY_SEPARATOR) !== 0) {
        throw new RuntimeException('A private instance configuration under .local/ is required.');
    }
    $config = json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
    $profiles = [
        'testnet' => [
            'network_label' => 'BTG Testnet v3',
            'expected_chain' => 'test',
            'expected_hrp' => 'tbtg',
            'expected_genesis' => '00000000e0781ebe24b91eedc293adfea2f557b53ec379e78959de3853e6f9f6',
        ],
        'notarynet' => [
            'network_label' => 'BTG NoteNet',
            'expected_chain' => 'notarynet',
            'expected_hrp' => 'tnbtg',
            'expected_genesis' => '00000008819873e925422c1ff0f99f7cc9bbb232af63a077a480a3633bee1ef6',
        ],
    ];
    $profile = $config['profile'] ?? '';
    if (!is_string($profile) || !isset($profiles[$profile])) {
        throw new RuntimeException('An explicit BTG network profile is required.');
    }
    foreach (['rpc_user', 'rpc_pass', 'wallet_name', 'wallet_identity_address'] as $key) {
        if (!is_string($config[$key] ?? null) || $config[$key] === '') {
            throw new RuntimeException("Missing instance setting: {$key}");
        }
    }
    if (preg_match('/[:\r\n]/', $config['rpc_user']) || preg_match('/[\r\n]/', $config['rpc_pass']) ||
        !preg_match('/\A[a-zA-Z0-9_-]{1,80}\z/', $config['wallet_name'])) {
        throw new RuntimeException('Invalid RPC credentials or faucet wallet name.');
    }
    foreach (['access_token', 'client_hash_key', 'signed_anchor_hash'] as $key) {
        if (!is_string($config[$key] ?? null) || !preg_match('/\A[0-9a-f]{64}\z/', $config[$key])) {
            throw new RuntimeException("Expected a 64-character hex value for {$key}");
        }
    }
    if ($config['access_token'] === $config['client_hash_key']) {
        throw new RuntimeException('Use separate random values for the token and client hashing key.');
    }
    foreach (['signed_anchor_height', 'amount_sats', 'max_fee_sats', 'destination_cooldown_seconds',
              'client_cooldown_seconds', 'network_window_seconds', 'network_max_claims',
              'network_max_spend_sats', 'rpc_port'] as $key) {
        if (!is_int($config[$key] ?? null) || $config[$key] < 1) {
            throw new RuntimeException("Expected a positive integer for {$key}");
        }
    }
    if ($config['rpc_port'] > 65535 || $config['amount_sats'] > $config['network_max_spend_sats'] ||
        $config['network_max_spend_sats'] > 2100000000000000 ||
        $config['max_fee_sats'] > $config['amount_sats'] ||
        !is_bool($config['enabled'] ?? null) ||
        !is_string($config['fee_rate_btc_kvb'] ?? null) ||
        !preg_match('/\A0\.[0-9]{8}\z/', $config['fee_rate_btc_kvb']) ||
        $config['fee_rate_btc_kvb'] === '0.00000000') {
        throw new RuntimeException('Invalid payout, fee, enable switch, or RPC port configuration.');
    }
    $database = dirname($path) . DIRECTORY_SEPARATOR . 'claims.sqlite3';
    if (is_link($database)) {
        throw new RuntimeException('The claim database must be a file in the instance directory.');
    }
    $locks = __DIR__ . '/.local/locks';
    if (!is_dir($locks) && !mkdir($locks, 0700, true) && !is_dir($locks)) {
        throw new RuntimeException('Could not create the wallet lock directory.');
    }
    $lockKey = hash('sha256', $profile . ':' . $config['wallet_name']);
    return $profiles[$profile] + [
        'rpc_url' => 'http://127.0.0.1:' . $config['rpc_port'],
        'database' => $database,
        'wallet_lock_file' => $locks . '/' . $lockKey . '.lock',
    ] + $config;
}

function faucet_service(array $config): PayoutService
{
    $db = new PDO('sqlite:' . $config['database'], options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    return new PayoutService($db, $config, new CoreWalletRpc($config));
}

function faucet_headers(): void
{
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
}

function faucet_submit_request(array $config, array $request, string $token): array
{
    if (!hash_equals($config['access_token'], $token)) {
        return ['status' => 'access_denied'];
    }
    if (($request['network'] ?? null) !== $config['profile']) {
        return ['status' => 'wrong_network'];
    }
    $id = $request['request_id'] ?? null;
    $address = $request['address'] ?? null;
    if (!is_string($id) || !preg_match('/\A[0-9a-f]{32}\z/', $id) ||
        !is_string($address) || !preg_match('/\A[A-Za-z0-9]{14,120}\z/', $address)) {
        return ['status' => 'invalid_request'];
    }
    $ip = inet_pton($_SERVER['REMOTE_ADDR'] ?? '');
    if ($ip === false) {
        return ['status' => 'access_denied'];
    }
    $client = hash_hmac('sha256', $ip, hex2bin($config['client_hash_key']));
    return faucet_service($config)->claim($id, $address, $client);
}

function faucet_status_code(string $status): int
{
    return match ($status) {
        'ok' => 200,
        'invalid_request', 'invalid_address', 'wrong_network' => 400,
        'access_denied' => 403,
        'request_conflict' => 409,
        'rate_limited', 'daily_cap' => 429,
        default => 503,
    };
}

function faucet_json(int $code, array $body): never
{
    faucet_headers();
    header('Content-Type: application/json; charset=utf-8');
    http_response_code($code);
    echo json_encode($body + ['source' => '/source.tar.gz'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    exit;
}
