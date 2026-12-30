# Stapleport for Grav

Accept a fixed tip on a Grav page. The plugin creates an invoice locally in SQLite, derives a dedicated payment address from a configured Collect Hub contract, and reads cumulative on-chain receipts using your JSON-RPC endpoint. Readers can scan the address, copy it or pay using an EVM wallet. The plugin handles payment display and verification only.

## Install and configure

Use Grav 2.2.47 and 64-bit PHP 8.2+ with cURL and PDO SQLite. [Download the release](https://github.com/ZWJKFLC/grav-plugin-stapleport/releases/latest), unzip it into `user/plugins/stapleport`, and enable it. Put `[stapleport]` on its own line in a Markdown page. Clear Grav and proxy caches after changing configuration.

Create an empty SQLite file in a private directory outside the document root and make it writable by the PHP service account. Configure the plugin in Grav Admin or set the following environment variables for the PHP worker. Environment variables take precedence. Put provider URLs with private credentials in `SP_RPC` only.

| Setting | Value |
| --- | --- |
| `SP_ORIGIN` | Exact site origin with no trailing slash, for example `https://example.org`. Local testing also accepts `http://127.0.0.1:8080`. |
| `SP_DB` | Absolute path to the existing private SQLite file. Use separate files for test and live modes. |
| `SP_TREASURY` | Public EVM address you control for receiving swept funds. Enter a public address only. |
| `SP_MODE` | `test` or `live`. Defaults to `test`. |
| `SP_AMOUNT` | Fixed amount with two decimal places, for example `1.00`. |
| `SP_CURRENCY` | `USD` (default) or `EUR`. |
| `SP_RPC` | Trusted HTTPS EVM RPC endpoint, or a loopback HTTP endpoint for local or self-hosted use. It must support JSON-RPC batches, `web3_sha3`, `finalized` and block-pinned `eth_call`. |
| `SP_HUB` | Address of a compatible Collect Imputations v1 Hub already deployed on the selected chain. |
| `SP_CHAIN_ID` | Test chain ID (default `78756`) or `56` in live mode. Set it explicitly for any other test chain. |

Use a synchronized RPC and a Hub deployment whose implementation and upgrade control you trust. Treat the RPC as an input to payment decisions. The plugin never needs your treasury key. [Stapleport SelfSweep](https://github.com/Stapleport/Stapleport_SelfSweep) provides tools for reading on-chain data and sweeping funds to your treasury. Neither the plugin nor SelfSweep includes the Solidity source code or deployment scripts for the production Collect Hub.

## Try a payment

In test mode, use a configured EVM development or test chain with an 18-decimal native asset. Add that chain to the payer wallet, fund the wallet with test assets through your test environment, then create a tip and send the displayed amount. The checkout reports confirmation when the configured node finalizes the exact cumulative payment. Test payments are recorded as simulated.

In live mode, the only supported asset is [18-decimal USDT on BNB Smart Chain](https://bscscan.com/token/0x55d398326f99059fF775485246999027B3197955). Use the exact displayed amount and keep BNB for gas. Live transfers are irreversible. To move confirmed funds to your treasury, use the Hub's sweep function from your own tooling, for example [SelfSweep](https://github.com/Stapleport/Stapleport_SelfSweep). The invoice in SQLite preserves the treasury, payment address and channel path for reconciliation and sweep.

## Confirmations, migration and privacy

- Within the 30-minute payment window, checkout accepts the exact total, including split transfers. Partial or not-yet-finalized receipts wait for confirmation. Overpayments and payments whose timely arrival cannot be established go to manual review. The browser stops offering payment when the window closes and keeps checking for finality. Review exceptions against your RPC before asking anyone to pay again.
- Before upgrading from v1.x, back up SQLite and reconcile outstanding checkout links. Existing unconfirmed v1 invoices go to manual review because they lack a locally pinned baseline. Existing completed records are retained. Keep the old Hub, treasury and chain details for recovery when changing those settings.
- Each IP can create up to three invoices per minute, with a site-wide limit of 30 per minute. If a reverse proxy fronts PHP, set independent per-client limits there. Expired public checkout links are retired after 30 days when new orders are created. SQLite retains order and channel data for reconciliation. Back it up and monitor disk usage.
- USD invoices use no external quote service. EUR requests use the ECB rate via `api.frankfurter.dev`, rounded up to the cent. The configured RPC sees your server IP and on-chain queries. The checkout browser polls only the same Grav site. Exclude `sp_tip`, `sp_checkout` and `sp_status` query URLs from proxy caches, analytics and URL logs. Keep checkout links private.

## Development

The prebuilt page is included. Run `npm ci && npm test && npm run build` inside `ui`. See LICENSE and THIRD_PARTY.txt.

[Email agent@stapleport.com](mailto:agent@stapleport.com) for help with setup or a test payment. You can also use `/ask` in [Collect support on Discord](https://discord.gg/R2mCNM9GgT). Keep keys, recovery phrases, checkout links and customer details private.
