# Deploy to NEOSERV (pawvio.pixel-aura.si)

Shared cPanel hosting (Apache + PHP + MySQL), no Node on the server.

```
push to main ─► GitHub Actions: validate → build → audit → E2E ─► (all green) push build/ to `deploy` branch
                                                                         │
NEOSERV cron (every 5 min): pawvio-pull.sh ◄─────────────────────────────┘  git pull (read-only deploy key) → rsync into web root
```

No FTP passwords, no deploy tokens in GitHub. A failing test means nothing reaches the server.

## What is set up on the server

| What | Where |
|---|---|
| Web root | `/home/tilen/pawvio.pixel-aura.si` |
| Config (secrets) | `/home/tilen/pawvio-config.php` – above the web root, edit in cPanel File Manager |
| Database | MySQL `tilen_pawvio`, user `tilen_pawvio` – tables are created on the first API request |
| Pull script | `/home/tilen/pawvio-pull.sh` (copy of `scripts/server-pull.sh`) |
| SSH key | `~/.ssh/pawvio_deploy` – its public half is a read-only deploy key on the GitHub repo |
| Cron | `*/5` pull script, `*/5` `api/cron.php` (CAPI / Klaviyo retries) |

## Secrets (filled in by hand in `pawvio-config.php`)

- `db.pass` – MySQL user password
- `meta.access_token` – CAPI token (keep `test_event_code` = `TEST17013` for the demo)
- `stripe.secret_key` (`sk_test_…`) + `stripe.webhook_secret`, then `stripe.mock` → `false`
- `klaviyo.private_key`
- `admin.password` – for `/admin`

Empty secret = that integration runs in dry-run mode (payload stored and visible in /admin, nothing sent).

## Stripe webhook (test mode)

Developers → Webhooks → Add endpoint `https://pawvio.pixel-aura.si/api/stripe-webhook`, event `checkout.session.completed`.

## Check after deploy

```bash
BASE_URL=https://pawvio.pixel-aura.si ADMIN_PASSWORD=… npx playwright test
```
Then Meta Events Manager → Test events (TEST17013): Lead and Purchase appear once each, deduplicated (browser + server).
