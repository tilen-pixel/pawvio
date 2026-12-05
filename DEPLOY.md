# Deploy to NEOSERV (pawvio.pixel-aura.si)

Shared hosting, Apache + PHP 8.x + MySQL. No Node on the server: GitHub Actions builds and uploads.

## One-time setup

1. **MySQL** (cPanel → MySQL Databases): create database + user with ALL privileges. Tables are created automatically on the first API request (`db/schema.mysql.sql`).
2. **Config** – copy `config.example.php` to `pawvio-config.php` in the folder *above* the subdomain's web root
   (the API looks for `../pawvio-config.php` first). Fill in:
   - `db.dsn`, `db.user`, `db.pass`
   - `meta.access_token` (CAPI token), keep `test_event_code` = `TEST17013` for the demo
   - `stripe.secret_key` (`sk_test_…`), `stripe.webhook_secret` (step 4)
   - `klaviyo.private_key`
   - `admin.password` (or `admin.password_hash`)
   - `cron_key` (any random string)
3. **GitHub** → repo Settings → Secrets and variables → Actions:
   - Secrets: `FTP_SERVER`, `FTP_USERNAME`, `FTP_PASSWORD`, `FTP_SERVER_DIR` (web root of the subdomain, ending with `/`)
   - Variable: `DEPLOY_ENABLED` = `true`
   Every push to `main` now runs validate → build → audit → E2E, and only then uploads `build/`.
4. **Stripe** (test mode) → Developers → Webhooks → Add endpoint
   `https://pawvio.pixel-aura.si/api/stripe-webhook`, event `checkout.session.completed`. Copy the signing secret into the config.
5. **Cron** (NEOSERV panel → Cron jobs), every 5 minutes:
   `php ~/path/to/webroot/api/cron.php` – or, if only URL cron is available:
   `https://pawvio.pixel-aura.si/api/cron?key=<cron_key>`

## Check after deploy

```bash
BASE_URL=https://pawvio.pixel-aura.si ADMIN_PASSWORD=… npx playwright test
```
Runs the same funnel against real Stripe test checkout. Then open Meta Events Manager → Test events (code TEST17013):
Lead and Purchase should each appear once, marked as deduplicated (browser + server).
