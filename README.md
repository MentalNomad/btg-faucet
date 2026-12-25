# Bitcoin Gold test-network faucet

This PHP/SQLite faucet is a BTG adaptation of [Tech1k/CypherFaucet at 976b992](https://github.com/Tech1k/cypherfaucet.com/tree/976b992f8998ae14cc49b9a7d56c41694aed93c3). It supports isolated BTG Testnet v3 and Bitcoin Gold NoteNet profiles, with separate configuration, access code, budget, wallet and claim database for each instance. Do not point it at mainnet.

Start from OPERATIONS.md and the example configurations. Build or install the licensed dependencies, create a dedicated wallet and confirm a post-genesis anchor for the intended chain. Keep the live configuration, access tokens, wallet material and SQLite data outside the repository. The upstream source and author attribution are preserved through the AGPL v3 license and SECURITY.md.

This source-only snapshot is based on local 8999342. It excludes qualification logs, generated archives, fixtures, credentials and running state. It is not evidence of a public deployment. SECURITY.md and tech1k.txt are retained upstream notices. They refer to CypherFaucet upstream, not a BTG-operated public service or a BTG security reporting address.

## December 12 source refresh

Preserves the readiness, stored receipt and form-retry fixes from 351cd86. The coordinator passed offline lint, confinement, concurrency and CGI checks. Fresh Core acceptance remains open; no hosted deployment is implied.
