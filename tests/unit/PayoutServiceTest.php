<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

require_once __DIR__ . '/../../faucet_lib.php';

final class FakeWallet
{
    public array $prepared = [];
    public array $sent = [];
    public array $present = [];
    public bool $failBeforeSigning = false;
    public bool $failBroadcast = false;
    public bool $loseReply = false;
    public bool $wrongIdentity = false;
    public int $fee = 20;
    public ?string $sendLog = null;

    public function assertIdentity(array $config): void
    {
        if ($this->wrongIdentity) {
            throw new DomainException('identity_mismatch');
        }
    }

    public function hasFunds(int $required): bool
    {
        return true;
    }

    public function validateAddress(string $address, array $config): array
    {
        if (!str_starts_with($address, 'tbtg1')) {
            throw new DomainException('invalid_address');
        }
        return ['address' => $address, 'script' => hash('sha256', $address)];
    }

    public function createSignedPayout(string $address, string $script, int $amount, string $rate, int $cap): array
    {
        if ($this->failBeforeSigning) {
            throw new RuntimeException('RPC disconnected');
        }
        if ($this->fee > $cap) {
            throw new DomainException('fee_limit');
        }
        $raw = bin2hex("signed:$script:$amount");
        $this->prepared[] = $raw;
        return ['rawtx' => $raw, 'txid' => hash('sha256', $raw), 'fee_sats' => $this->fee, 'outputs' => [$amount]];
    }

    public function findTransaction(string $txid): bool
    {
        return isset($this->present[$txid]);
    }

    public function broadcast(string $raw, string $txid): string
    {
        $this->sent[] = $raw;
        if ($this->sendLog !== null) {
            file_put_contents($this->sendLog, $txid . PHP_EOL, FILE_APPEND | LOCK_EX);
        }
        if ($this->failBroadcast) {
            throw new RuntimeException('disconnected before broadcast');
        }
        $this->present[$txid] = true;
        if ($this->loseReply) {
            throw new RuntimeException('lost response');
        }
        return $txid;
    }
}

function check(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException("Failed: $label");
    }
}

function config(string $lock): array
{
    return ['profile' => 'testnet', 'expected_chain' => 'test', 'expected_genesis' => 'genesis',
        'signed_anchor_height' => 38500, 'signed_anchor_hash' => 'anchor', 'expected_hrp' => 'tbtg',
        'wallet_name' => 'unit', 'wallet_identity_address' => 'tbtg1qwallet', 'wallet_lock_file' => $lock,
        'enabled' => true, 'amount_sats' => 50000, 'max_fee_sats' => 1000, 'fee_rate_btc_kvb' => '0.00001000',
        'destination_cooldown_seconds' => 3600, 'client_cooldown_seconds' => 3600,
        'network_window_seconds' => 86400, 'network_max_claims' => 2, 'network_max_spend_sats' => 150000];
}

function claim(PayoutService $service, int $n, string $address = 'tbtg1recipient', string $client = 'client'): array
{
    return $service->claim(sprintf('%032x', $n), $address, hash('sha256', $client));
}

function cases(array $config): void
{
    $db = new PDO('sqlite::memory:');
    $wallet = new FakeWallet();
    $service = new PayoutService($db, $config, $wallet);
    $receipt = claim($service, 1);
    check($receipt['status'] === 'ok', 'initial payout');
    check(claim($service, 1) === $receipt && count($wallet->sent) === 1, 'stable retry');
    check(claim($service, 1, 'tbtg1another')['status'] === 'request_conflict', 'request destination binding');
    check(claim($service, 2, 'tbtg1recipient', 'other')['status'] === 'rate_limited', 'destination cooldown');
    check(claim($service, 2, 'tbtg1another')['status'] === 'rate_limited', 'client cooldown');
    check(claim($service, 2, 'tnbtg1wrong')['status'] === 'invalid_address', 'address network');
    $wallet->wrongIdentity = true;
    check(claim($service, 2)['status'] === 'identity_mismatch', 'backend identity gate');
    $wallet->wrongIdentity = false;
    check(claim($service, 2, 'tbtg1another', 'second')['status'] === 'ok', 'second payout');
    check(claim($service, 3, 'tbtg1third', 'third')['status'] === 'daily_cap', 'network claim cap');
    $health = $service->health();
    check(!$health['ready'] && $health['claim_limit'] === 'daily_cap', 'window full');
    $db->exec('UPDATE faucet_claims SET created_at = created_at - 86400');
    $health = $service->health();
    check(!$health['ready'] && $health['claim_limit'] === 'budget_exhausted',
        'expired window releases count but keeps lifetime spend');
    $higherCap = ['network_max_claims' => 10, 'enabled' => true] + $config;
    $service = new PayoutService($db, $higherCap, $wallet);
    check(claim($service, 3, 'tbtg1third', 'third')['status'] === 'budget_exhausted', 'lifetime amount plus max fee cap');
    check(claim($service, 1) === $receipt, 'receipt survives exhausted budget');
    foreach (['wallet_identity_address', 'signed_anchor_hash'] as $key) {
        $rejected = false;
        try {
            new PayoutService($db, [$key => 'different'] + $config, $wallet);
        } catch (DomainException) {
            $rejected = true;
        }
        check($rejected, "database binding for $key");
    }

    $db = new PDO('sqlite::memory:');
    $wallet = new FakeWallet();
    $cost = $config['amount_sats'] + $config['max_fee_sats'];
    $service = new PayoutService($db, ['network_max_spend_sats' => $cost - 1] + $config, $wallet);
    check(!$service->health()['ready'], 'budget must include the full fee cap');
    $service = new PayoutService($db, ['network_max_spend_sats' => $cost] + $config, $wallet);
    check($service->health()['ready'], 'exact budget for one claim');
    $wallet->fee = $config['max_fee_sats'] + 1;
    check(claim($service, 1)['status'] === 'send_failed', 'fee cap');
    check($db->query("SELECT state FROM faucet_claims")->fetchColumn() === 'failed' && !$wallet->sent,
        'fee failure preserves request ID and releases spend quota');
    check($service->health()['ready'], 'failed claim releases capacity');
    $wallet->fee = 20;
    $wallet->loseReply = true;
    check(claim($service, 2)['status'] === 'ok' && count($wallet->sent) === 1,
        'lost response with mempool transaction');
    check(!$service->health()['ready'], 'accepted claim holds its full fee cap');
}

function restart(array $config, string $path): void
{
    $wallet = new FakeWallet();
    $wallet->failBeforeSigning = true;
    $service = new PayoutService(new PDO('sqlite:' . $path), $config, $wallet);
    check(claim($service, 1)['status'] === 'send_pending' && !$wallet->sent, 'reserved before signing');
    $health = $service->health();
    check(!$health['ready'] && $health['pending_count'] === 1, 'reservation blocks readiness');
    check(claim($service, 2, 'tbtg1another', 'second')['status'] === 'faucet_unavailable' &&
        $service->health()['pending_count'] === 1, 'pending work blocks a second reservation');
    unset($service);
    $wallet->failBeforeSigning = false;
    $wallet->failBroadcast = true;
    $service = new PayoutService(new PDO('sqlite:' . $path), $config, $wallet);
    $pending = claim($service, 1);
    check($pending['status'] === 'send_pending' && count($wallet->sent) === 1, 'signed before failed broadcast');
    unset($service);
    $wallet->failBroadcast = false;
    $service = new PayoutService(new PDO('sqlite:' . $path), $config, $wallet);
    check($service->recover()['accepted'] === 1, 'restart replays persisted signed bytes');
    $receipt = claim($service, 1);
    check($receipt['status'] === 'ok' && $receipt['txid'] === $pending['txid'] &&
        $wallet->sent === [$wallet->prepared[0], $wallet->prepared[0]] && count($wallet->prepared) === 1,
        'same bytes, txid and receipt after restart');
    $disabled = new PayoutService(new PDO('sqlite:' . $path), ['enabled' => false, 'amount_sats' => 99] + $config, $wallet);
    check(claim($disabled, 1) === $receipt, 'historical amount available while disabled');
    try {
        $disabled->recover();
        check(false, 'disabled recovery must fail');
    } catch (DomainException) {
    }
}

function race(array $config, string $base, bool $sameRequest): void
{
    $path = "$base.sqlite";
    $config['network_max_claims'] = 1;
    file_put_contents("$base.json", json_encode($config, JSON_THROW_ON_ERROR));
    $processes = [];
    $extension = ini_get('extension_dir');
    foreach ([1, $sameRequest ? 1 : 2] as $id) {
        $args = [PHP_BINARY, '-n', '-d', "extension_dir=$extension", '-d', 'extension=pdo_sqlite',
            __FILE__, '--worker', $base, (string)$id];
        $process = proc_open($args, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        check(is_resource($process), 'concurrency test subprocess launched');
        $processes[] = [$process, $pipes];
    }
    $statuses = [];
    foreach ($processes as [$process, $pipes]) {
        $statuses[] = trim(stream_get_contents($pipes[1]));
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        check(proc_close($process) === 0, "concurrency test child exit ($error)");
    }
    sort($statuses);
    check($statuses === ($sameRequest ? ['ok', 'ok'] : ['daily_cap', 'ok']), 'concurrent claim results');
    $db = new PDO('sqlite:' . $path);
    check($db->query("SELECT COUNT(*) FROM faucet_claims WHERE state = 'broadcast'")->fetchColumn() === 1,
        'exactly one concurrent reservation');
    check(count(file("$base.sends")) === 1, 'exactly one concurrent broadcast call');
}

if (($argv[1] ?? '') === '--worker') {
    [, , $base, $id] = $argv;
    $config = json_decode(file_get_contents("$base.json"), true, flags: JSON_THROW_ON_ERROR);
    $wallet = new FakeWallet();
    $wallet->sendLog = "$base.sends";
    $service = new PayoutService(new PDO("sqlite:$base.sqlite"), $config, $wallet);
    echo claim($service, (int)$id, "tbtg1recipient$id", "client$id")['status'];
    exit;
}

$dir = dirname(__DIR__, 2) . '/.local/unit-' . bin2hex(random_bytes(6));
mkdir($dir, 0700, true);
$config = config("$dir/wallet.lock");
try {
    cases($config);
    restart($config, "$dir/restart.sqlite");
    race($config, "$dir/duplicate", true);
    race($config, "$dir/quota", false);
    echo "Payout service tests passed\n";
} finally {
    foreach (glob("$dir/*") as $file) {
        unlink($file);
    }
    rmdir($dir);
}
