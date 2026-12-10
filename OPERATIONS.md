# Wallet and instance operations

Use fresh local nodes, wallets, RPC credentials, test funds and web ports. Reserve one dedicated faucet wallet and one claim database per instance. Keep the wallet, its private keys, SQLite files and configuration outside `public/`. Set filesystem permissions so only the local operator and faucet process can read the instance directory. Bind Core RPC and the PHP development server to loopback. The built-in server and instance access code support local qualification.

## Pin and check each Core

| Instance | Selected wallet-enabled Core | Identity |
|---|---|---|
| Testnet v3 | BTG Core 31.2 source `27938ae094296b94225eb080ad7b581f60337125`. Windows daemon SHA-256 `cf85a4e19a602d81b5a71f1bb9f415afe6122614e20269c1f35b9ab119036cab`. | `-testnet`, RPC chain `test`, HRP `tbtg`. The example uses the supplied archive's height 107749 anchor. |
| NoteNet | Local miner Core source `a7331633a6cf2cea193807dbbea468be4f67ff66`. Windows daemon SHA-256 `80e6eced04805d42e6cc3fd386ca32821deb215e4bc1d738f1bbd3d87e36e2e1`. | `-chain=notarynet`, RPC chain `notarynet`, HRP `tnbtg`. Pin a verified block on the intended signed chain above genesis. |

Start each binary with a separate explicit `-datadir` and `-conf`. The Core config needs the chosen network, `server=1`, its own loopback RPC port and credentials. Put network-specific bind settings in `[test]` or `[notarynet]`. For isolated qualification disable P2P connections, discovery and seed lookup. Follow the runners under [qualification/](qualification/) for exact isolated flags and fixtures. On the NoteNet backend use the verified block signing challenge. The payout wallet holds receiving and spending keys only. The block producer retains its challenge keys in a separate wallet or process.

Use the selected build's `bitcoin-cli` with the dedicated node config and datadir for the following calls.

1. Call `getblockchaininfo`, then `getblockhash 0` and `getblockhash <anchor-height>`. Compare the results with the intended chain's independently recorded genesis and anchor. Wait until the node finishes initial block download.
2. Call `createwallet <faucet-wallet>` and target it explicitly with `-rpcwallet=<faucet-wallet>`. Generate a permanent identity address with `getnewaddress "Faucet identity" bech32`. Check that `getaddressinfo` reports ownership and the address begins with the selected HRP. Record it in `wallet_identity_address`. Keep this address and the client hashing key with the ledger backup. The database binds to them, the wallet name and the chain anchor.
3. Verify `getwalletinfo` shows the exact wallet name and private keys enabled. Keep one instance per wallet. Enable claims only after the instance's identity and spendable-funding checks pass.

## Fund and cap

Generate a fresh `getnewaddress "Faucet funding" bech32` on the receiving faucet wallet. Confirm its HRP and ownership against that wallet. Send synthetic BTG from an operator-controlled wallet on the same isolated chain and wait for confirmation. If funding by coinbase, wait for coinbase maturity before forwarding funds. NoteNet's producer can fund the faucet without sharing any private keys. Check available confirmed outputs with `listunspent 1` and set `enabled` only once enough confirmed balance covers at least the payout plus the fee cap.

Amounts, the fee cap and the lifetime budget use integer satoshis. `fee_rate_btc_kvb` is an eight-decimal BTG-per-kilovirtual-byte string for the legacy Core RPC field. The service holds each payout plus its maximum fee against the lifetime budget. The claim window separately caps claim count, with client and destination cooldowns. Disabled instances accept receipt lookups while the backend is available.

## Back up and restore

1. Set `enabled` false and stop the web process and any recovery invocation. Keep the Core node running for `backupwallet <absolute-backup-path>` on the named faucet wallet. Use a protected destination and record the chain anchor and tip, exact source revision, wallet name and the backup time.
2. With the service stopped, copy the configuration and the claim database as one set. Include any `claims.sqlite3-wal` and `claims.sqlite3-shm` that remain beside the database, or use SQLite's online backup command on a consistent connection. Protect all copies. Signed transaction bytes are in the ledger and may be spendable when broadcast.
3. Restore into a separate clean instance with claims disabled. Core31 supports `restorewallet <faucet-wallet> <backup-path>`. For the pinned NoteNet build, place the backup as `wallet.dat` in a fresh directory under its explicit wallet directory, then call `loadwallet <faucet-wallet>` using the original faucet wallet name. Perform wallet placement with the destination Core stopped. Never overwrite an existing wallet.
4. Verify the chain anchor, name and wallet identity address again. Restore the matching database and client hashing key. Compare wallet transaction history since the backup tip with the claim ledger. A stale or missing ledger can lose request IDs for already-paid transactions. Keep the service disabled until every such payment is accounted for and the original signed bytes are available for any pending payout. Preserve the original wallet and ledger until the restored instance has passed checks.
5. After verification, enable the instance and run `./tools/faucet.ps1 recover -Config <instance-config>` before reopening the form. This resolves signed work first, then resumes any reserved intent. A missing mempool entry or inconclusive reply leaves the same signed transaction pending. Use the health endpoint and wallet RPC to inspect it. Following a reorg or eviction, locate the original txid and rebroadcast its stored bytes if still valid. Keep the claim and its reservation while a spend outcome is uncertain.
