# Bitcoin Gold test-network faucet

This PHP/SQLite faucet is a BTG adaptation of Tech1k/CypherFaucet at 976b992. It supports isolated BTG Testnet v3 and Bitcoin Gold NoteNet profiles, with separate configuration, access code, budget, wallet and claim database for each instance. Do not point it at mainnet.

Start from OPERATIONS.md and the example configurations. Build or install the licensed dependencies, create a dedicated wallet and confirm a post-genesis anchor for the intended chain. Keep the live configuration, access tokens, wallet material and SQLite data outside the repository. The upstream source and author attribution are preserved through the AGPL v3 license and SECURITY.md.

This source-only snapshot is based on local 8999342. It excludes qualification logs, generated archives, fixtures, credentials and running state. It is not evidence of a public deployment. The base project linked above retains its own contact and reporting scope.
