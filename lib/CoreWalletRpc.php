<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Adapted from the CypherFaucet Core RPC flow by Tech1k. See LICENSE.
declare(strict_types=1);

final class CoreWalletRpc
{
    public function __construct(private readonly array $config) {}

    private function call(string $method, array $params = []): mixed
    {
        $wallet = rawurlencode($this->config['wallet_name']);
        $curl = curl_init($this->config['rpc_url'] . '/wallet/' . $wallet);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode([
                'jsonrpc' => '1.0', 'id' => 'btg-faucet', 'method' => $method, 'params' => $params,
            ], JSON_THROW_ON_ERROR),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_USERPWD => $this->config['rpc_user'] . ':' . $this->config['rpc_pass'],
            CURLOPT_NOPROXY => '*',
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 8,
        ]);
        $body = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $reply = is_string($body) ? json_decode($body, true) : null;
        if ($status !== 200 || !is_array($reply) || ($reply['error'] ?? null) !== null ||
            ($reply['id'] ?? null) !== 'btg-faucet' || !array_key_exists('result', $reply)) {
            throw new RuntimeException('RPC failed for ' . $method);
        }
        return $reply['result'];
    }

    public function assertIdentity(array $config): void
    {
        $chain = $this->call('getblockchaininfo');
        if (($chain['chain'] ?? null) !== $config['expected_chain'] ||
            ($chain['initialblockdownload'] ?? true) !== false ||
            ($chain['blocks'] ?? 0) < $config['signed_anchor_height'] ||
            $this->call('getblockhash', [0]) !== $config['expected_genesis'] ||
            $this->call('getblockhash', [$config['signed_anchor_height']]) !== $config['signed_anchor_hash']) {
            throw new DomainException('identity_mismatch');
        }
        $wallet = $this->call('getwalletinfo');
        $address = $config['wallet_identity_address'];
        $info = $this->call('getaddressinfo', [$address]);
        if (($wallet['walletname'] ?? null) !== $config['wallet_name'] ||
            ($wallet['private_keys_enabled'] ?? false) !== true ||
            ($wallet['external_signer'] ?? false) !== false ||
            ($info['ismine'] ?? false) !== true || ($info['iswatchonly'] ?? false) !== false ||
            ($info['iswitness'] ?? false) !== true || ($info['address'] ?? null) !== $address ||
            !str_starts_with($address, $config['expected_hrp'] . '1')) {
            throw new DomainException('identity_mismatch');
        }
    }

    public function validateAddress(string $address, array $config): array
    {
        $addressInfo = $this->call('validateaddress', [$address]);
        $canonical = $addressInfo['address'] ?? '';
        $script = $addressInfo['scriptPubKey'] ?? '';
        $supported = preg_match('/\A(?:76a914[0-9a-f]{40}88ac|a914[0-9a-f]{40}87|0014[0-9a-f]{40}|0020[0-9a-f]{64})\z/', $script);
        if (($addressInfo['isvalid'] ?? false) !== true || $canonical === '' ||
            !$supported ||
            (($addressInfo['iswitness'] ?? false) && !str_starts_with($canonical, $config['expected_hrp'] . '1'))) {
            throw new DomainException('invalid_address');
        }
        return ['address' => $canonical, 'script' => $script];
    }

    private function spendableOutputs(): array
    {
        return array_filter($this->call('listunspent', [1, 9999999, [], false]),
            static fn(array $output): bool => ($output['spendable'] ?? true) && ($output['solvable'] ?? false));
    }

    public function hasFunds(int $required): bool
    {
        $wallet = $this->call('getwalletinfo');
        return ($wallet['unlocked_until'] ?? 1) > 0 &&
            array_sum(array_map(static fn(array $out): int => self::btcToSats($out['amount']),
                $this->spendableOutputs())) >= $required;
    }

    public function createSignedPayout(string $address, string $script, int $amount, string $feeRate, int $maxFee): array
    {
        $inputs = [];
        $inputValues = [];
        $sum = 0;
        $outputs = $this->spendableOutputs();
        usort($outputs, static fn(array $a, array $b): int =>
            self::btcToSats($b['amount']) <=> self::btcToSats($a['amount']));
        foreach ($outputs as $output) {
            $value = self::btcToSats($output['amount']);
            $inputs[] = ['txid' => $output['txid'], 'vout' => $output['vout']];
            $inputValues[$output['txid'] . ':' . $output['vout']] = $value;
            $sum += $value;
            if ($sum >= $amount + $maxFee) {
                break;
            }
        }
        if ($sum < $amount + $maxFee) {
            throw new DomainException('faucet_empty');
        }
        $created = $this->call('createrawtransaction', [$inputs, [$address => self::satsToBtc($amount)], 0, false]);
        // The service serializes its dedicated wallet. Avoid locks that can outlive a failed RPC.
        $funded = $this->call('fundrawtransaction', [$created, [
            'feeRate' => $feeRate, 'add_inputs' => false, 'replaceable' => false,
        ]]);
        if (self::btcToSats($funded['fee']) > $maxFee) {
            throw new DomainException('fee_limit');
        }
        // Both builds choose their active-network sighash. Explicit ALL fails on post-fork Testnet.
        $signed = $this->call('signrawtransactionwithwallet', [$funded['hex']]);
        if (($signed['complete'] ?? false) !== true) {
            throw new DomainException('incomplete_signature');
        }
        $raw = $signed['hex'];
        $decoded = $this->call('decoderawtransaction', [$raw]);
        $used = 0;
        foreach ($decoded['vin'] as $input) {
            $key = $input['txid'] . ':' . $input['vout'];
            if (!isset($inputValues[$key])) {
                throw new DomainException('unexpected_input');
            }
            $prevout = $this->call('gettxout', [$input['txid'], $input['vout'], true]);
            if (!isset($prevout['value']) || self::btcToSats($prevout['value']) !== $inputValues[$key]) {
                throw new DomainException('input_value_mismatch');
            }
            $used += $inputValues[$key];
            unset($inputValues[$key]);
        }
        $sent = 0;
        $recipients = [];
        $change = 0;
        foreach ($decoded['vout'] as $output) {
            $value = self::btcToSats($output['value']);
            $sent += $value;
            $spk = $output['scriptPubKey'];
            if ($spk['hex'] === $script) {
                $recipients[] = $value;
                continue;
            }
            $changeAddress = $spk['address'] ?? ($spk['addresses'][0] ?? '');
            $info = $changeAddress === '' ? [] : $this->call('getaddressinfo', [$changeAddress]);
            if (++$change > 1 || ($info['ismine'] ?? false) !== true ||
                ($info['iswatchonly'] ?? false) !== false || ($info['scriptPubKey'] ?? null) !== $spk['hex']) {
                throw new DomainException('unexpected_output');
            }
        }
        $fee = $used - $sent;
        if ($recipients !== [$amount] || $fee <= 0 || $fee > $maxFee ||
            $fee !== self::btcToSats($funded['fee'])) {
            throw new DomainException('payout_verification_failed');
        }
        $test = $this->call('testmempoolaccept', [[$raw]]);
        $txid = $decoded['txid'];
        if (($test[0]['allowed'] ?? false) !== true || ($test[0]['txid'] ?? null) !== $txid) {
            throw new DomainException('mempool_rejected');
        }
        return ['rawtx' => $raw, 'txid' => $txid, 'fee_sats' => $fee, 'outputs' => $recipients];
    }

    public function findTransaction(string $txid): bool
    {
        try {
            return is_array($this->call('getmempoolentry', [$txid]));
        } catch (RuntimeException) {
            try {
                $walletTx = $this->call('gettransaction', [$txid]);
                return ($walletTx['txid'] ?? null) === $txid && ($walletTx['confirmations'] ?? 0) > 0;
            } catch (RuntimeException) {
                return false;
            }
        }
    }

    public function broadcast(string $raw, string $txid): string
    {
        if (($this->call('decoderawtransaction', [$raw])['txid'] ?? null) !== $txid) {
            throw new DomainException('saved_transaction_mismatch');
        }
        return $this->call('sendrawtransaction', [$raw]);
    }

    private static function btcToSats(int|float|string $value): int
    {
        if (is_float($value)) {
            // Within the money range binary64 can distinguish every integer satoshi.
            $decimal = sprintf('%.8F', $value);
            if ((float)$decimal !== $value) {
                throw new DomainException('invalid_rpc_amount');
            }
        } else {
            $decimal = (string)$value;
        }
        if (!preg_match('/\A([0-9]{1,8})(?:\.([0-9]{1,8}))?\z/', $decimal, $parts)) {
            throw new DomainException('invalid_rpc_amount');
        }
        $sats = (int)$parts[1] * 100000000 + (int)str_pad($parts[2] ?? '', 8, '0');
        if ($sats > 2100000000000000) {
            throw new DomainException('invalid_rpc_amount');
        }
        return $sats;
    }

    private static function satsToBtc(int $sats): string
    {
        return sprintf('%d.%08d', intdiv($sats, 100000000), $sats % 100000000);
    }
}
