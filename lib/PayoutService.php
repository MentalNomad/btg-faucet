<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Claim reservations adapted from CypherFaucet by Tech1k. See LICENSE.
declare(strict_types=1);

final class PayoutService
{
    private readonly string $marker;

    public function __construct(
        private readonly PDO $db,
        private readonly array $config,
        private readonly object $wallet,
    ) {
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec('PRAGMA busy_timeout=10000');
        $this->db->exec('PRAGMA journal_mode=WAL');
        $this->db->exec('PRAGMA synchronous=FULL');
        $this->db->exec("CREATE TABLE IF NOT EXISTS faucet_claims (
            id INTEGER PRIMARY KEY,
            request_id TEXT NOT NULL UNIQUE,
            destination TEXT NOT NULL,
            destination_script TEXT NOT NULL,
            client_hash TEXT NOT NULL,
            amount_sats INTEGER NOT NULL,
            budget_sats INTEGER NOT NULL,
            fee_sats INTEGER,
            created_at INTEGER NOT NULL,
            state TEXT NOT NULL CHECK (state IN ('reserved', 'signed', 'broadcast', 'failed')),
            rawtx TEXT,
            txid TEXT,
            error_code TEXT
        )");
        $this->db->exec('CREATE INDEX IF NOT EXISTS faucet_claim_dest ON faucet_claims(destination_script, created_at)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS faucet_claim_client ON faucet_claims(client_hash, created_at)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS faucet_claim_state ON faucet_claims(state)');
        $this->db->exec('CREATE TABLE IF NOT EXISTS faucet_meta (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
        $identity = array_intersect_key($config, array_flip([
            'profile', 'expected_chain', 'expected_genesis', 'signed_anchor_height',
            'signed_anchor_hash', 'wallet_name', 'wallet_identity_address', 'client_hash_key',
        ]));
        ksort($identity);
        $this->marker = hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
        $insert = $this->db->prepare("INSERT OR IGNORE INTO faucet_meta(key, value) VALUES('identity', ?)");
        $insert->execute([$this->marker]);
        $bound = $this->db->query("SELECT value FROM faucet_meta WHERE key='identity'")->fetchColumn();
        if (!hash_equals($this->marker, (string)$bound)) {
            throw new DomainException('database_identity_mismatch');
        }
    }

    public function claim(string $requestId, string $address, string $clientHash): array
    {
        return $this->withWalletLock(function () use ($requestId, $address, $clientHash) {
            try {
                $this->wallet->assertIdentity($this->config);
            } catch (DomainException) {
                return ['status' => 'identity_mismatch'];
            } catch (RuntimeException) {
                return ['status' => 'faucet_unavailable'];
            }
            try {
                $destination = $this->wallet->validateAddress($address, $this->config);
            } catch (DomainException) {
                return ['status' => 'invalid_address'];
            } catch (RuntimeException) {
                return ['status' => 'faucet_unavailable'];
            }
            $existing = $this->findClaim($requestId);
            if ($existing !== false &&
                (!hash_equals($existing['destination_script'], $destination['script']) ||
                 !hash_equals($existing['client_hash'], $clientHash))) {
                return ['status' => 'request_conflict'];
            }
            if (!$this->config['enabled']) {
                return $existing === false ? ['status' => 'faucet_unavailable'] : $this->receipt($existing);
            }
            $this->recoverOutstanding();
            if ($existing !== false) {
                return $this->receipt($this->findClaim($requestId));
            }
            $claim = $this->reserve($requestId, $destination, $clientHash);
            if (isset($claim['status'])) {
                return $claim;
            }
            return $this->advance($claim);
        });
    }

    private function claimBudget(): int
    {
        return $this->config['amount_sats'] + $this->config['max_fee_sats'];
    }

    // Health is advisory. A reservation always rechecks the same limits inside BEGIN IMMEDIATE.
    private function capacity(int $now, ?string $script = null, ?string $client = null): array
    {
        $statement = $this->db->prepare("SELECT
            MAX(CASE WHEN destination_script = ? THEN created_at END) AS destination_latest,
            MAX(CASE WHEN client_hash = ? THEN created_at END) AS client_latest,
            COUNT(CASE WHEN created_at > ? THEN 1 END) AS window_count,
            COALESCE(SUM(budget_sats), 0) AS lifetime,
            COUNT(CASE WHEN state IN ('reserved', 'signed') THEN 1 END) AS pending_count
            FROM faucet_claims WHERE state <> 'failed'");
        $statement->execute([$script, $client, $now - $this->config['network_window_seconds']]);
        $usage = $statement->fetch(PDO::FETCH_ASSOC);
        $limit = match (true) {
            $usage['destination_latest'] !== null &&
                $usage['destination_latest'] > $now - $this->config['destination_cooldown_seconds'],
            $usage['client_latest'] !== null &&
                $usage['client_latest'] > $now - $this->config['client_cooldown_seconds'] => 'rate_limited',
            $usage['window_count'] >= $this->config['network_max_claims'] => 'daily_cap',
            $usage['lifetime'] + $this->claimBudget() > $this->config['network_max_spend_sats'] => 'budget_exhausted',
            default => null,
        };
        return ['claim_limit' => $limit, 'pending_count' => $usage['pending_count']];
    }

    private function reserve(string $requestId, array $destination, string $clientHash): array
    {
        $amount = $this->config['amount_sats'];
        $budget = $this->claimBudget();
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $now = time();
            $capacity = $this->capacity($now, $destination['script'], $clientHash);
            if ($capacity['pending_count'] > 0) {
                return ['status' => 'faucet_unavailable'];
            }
            if ($capacity['claim_limit'] !== null) {
                return ['status' => $capacity['claim_limit']];
            }
            $insert = $this->db->prepare("INSERT INTO faucet_claims
                (request_id, destination, destination_script, client_hash, amount_sats, budget_sats, created_at, state)
                VALUES (?, ?, ?, ?, ?, ?, ?, 'reserved')");
            $insert->execute([$requestId, $destination['address'], $destination['script'], $clientHash, $amount, $budget, $now]);
            $claim = $this->findClaim($requestId);
            $this->db->exec('COMMIT');
            return $claim;
        } finally {
            if ($this->db->inTransaction()) {
                $this->db->exec('ROLLBACK');
            }
        }
    }

    private function findClaim(string $requestId): array|false
    {
        $statement = $this->db->prepare('SELECT * FROM faucet_claims WHERE request_id = ?');
        $statement->execute([$requestId]);
        return $statement->fetch(PDO::FETCH_ASSOC);
    }

    private function advance(array $claim): array
    {
        if ($claim['state'] === 'reserved') {
            $claim = $this->prepare($claim);
        }
        if ($claim['state'] === 'signed') {
            $claim = $this->broadcast($claim);
        }
        return $this->receipt($claim);
    }

    private function prepare(array $claim): array
    {
        $feeCap = min($this->config['max_fee_sats'], $claim['budget_sats'] - $claim['amount_sats']);
        try {
            $signed = $this->wallet->createSignedPayout($claim['destination'], $claim['destination_script'],
                $claim['amount_sats'], $this->config['fee_rate_btc_kvb'], $feeCap);
            if (!preg_match('/\A(?:[0-9a-f]{2})+\z/', $signed['rawtx']) ||
                !preg_match('/\A[0-9a-f]{64}\z/', $signed['txid']) ||
                !is_int($signed['fee_sats']) || $signed['fee_sats'] < 1 || $signed['fee_sats'] > $feeCap ||
                $signed['outputs'] !== [$claim['amount_sats']]) {
                throw new DomainException('payout_verification_failed');
            }
        } catch (DomainException $error) {
            $statement = $this->db->prepare("UPDATE faucet_claims SET state = 'failed', error_code = ?
                WHERE id = ? AND state = 'reserved'");
            $statement->execute([$error->getMessage(), $claim['id']]);
            return $this->findClaim($claim['request_id']);
        } catch (RuntimeException) {
            return $claim;
        }
        // This autocommit write must succeed before anything calls sendrawtransaction.
        $statement = $this->db->prepare("UPDATE faucet_claims SET state = 'signed', rawtx = ?, txid = ?, fee_sats = ?
            WHERE id = ? AND state = 'reserved'");
        $statement->execute([$signed['rawtx'], $signed['txid'], $signed['fee_sats'], $claim['id']]);
        if ($statement->rowCount() !== 1) {
            throw new RuntimeException('Could not persist signed transaction');
        }
        return $this->findClaim($claim['request_id']);
    }

    private function broadcast(array $claim): array
    {
        $txid = $claim['txid'];
        if (!$this->wallet->findTransaction($txid)) {
            try {
                if ($this->wallet->broadcast($claim['rawtx'], $txid) !== $txid) {
                    return $claim;
                }
            } catch (RuntimeException | DomainException) {
                if (!$this->wallet->findTransaction($txid)) {
                    return $claim;
                }
            }
        }
        $statement = $this->db->prepare("UPDATE faucet_claims SET state = 'broadcast'
            WHERE id = ? AND state = 'signed' AND txid = ?");
        $statement->execute([$claim['id'], $txid]);
        return $this->findClaim($claim['request_id']);
    }

    private function receipt(array $claim): array
    {
        $status = match ($claim['state']) {
            'broadcast' => 'ok',
            'failed' => $claim['error_code'] === 'faucet_empty' ? 'faucet_unavailable' : 'send_failed',
            default => 'send_pending',
        };
        return ['status' => $status, 'claim_id' => $claim['id'], 'txid' => $claim['txid'],
            'amount_sats' => $claim['amount_sats']];
    }

    public function recover(): array
    {
        return $this->withWalletLock(function () {
            $this->wallet->assertIdentity($this->config);
            if (!$this->config['enabled']) {
                throw new DomainException('faucet_disabled');
            }
            return $this->recoverOutstanding();
        });
    }

    private function recoverOutstanding(): array
    {
        $report = ['processed' => 0, 'accepted' => 0, 'pending' => 0, 'failed' => 0];
        $claims = $this->db->query("SELECT * FROM faucet_claims WHERE state IN ('reserved', 'signed')
            ORDER BY CASE WHEN state = 'signed' THEN 0 ELSE 1 END, id")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($claims as $claim) {
            $report['processed']++;
            $result = $this->advance($claim);
            if ($result['status'] === 'send_pending') {
                $report['pending']++;
                break;
            }
            $report[$result['status'] === 'ok' ? 'accepted' : 'failed']++;
        }
        return $report;
    }

    public function health(): array
    {
        $capacity = $this->capacity(time());
        $identity = false;
        $funded = false;
        try {
            $this->wallet->assertIdentity($this->config);
            $identity = true;
            $funded = $this->wallet->hasFunds($this->claimBudget());
        } catch (RuntimeException | DomainException) {
        }
        return ['ready' => $identity && $funded && $this->config['enabled'] &&
                $capacity['pending_count'] === 0 && $capacity['claim_limit'] === null,
            'enabled' => $this->config['enabled'], 'profile' => $this->config['profile'],
            'identity_ok' => $identity, 'wallet_funded' => $funded] + $capacity;
    }

    private function withWalletLock(callable $operation): array
    {
        $lock = fopen($this->config['wallet_lock_file'], 'c');
        if ($lock === false) {
            throw new RuntimeException('Wallet lock unavailable');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('Wallet lock unavailable');
            }
            return $operation();
        } finally {
            fclose($lock);
        }
    }
}
