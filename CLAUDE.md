# Pawvio – working memory for agents

Pawvio is a demo D2C brand (dog joint supplement "Gelenk-Snacks", 19,90 €).
The repo shows the full ad-click → lead → checkout → purchase pipeline with
server-side tracking, built without plugins or frameworks on the backend.

## Architecture (read before changing anything)

| Part | Where | Notes |
|---|---|---|
| Breed landing pages | `src/` (Astro, static) | One template → every breed × every market. Data in `breeds/*.json`, UI strings in `markets/*.json`. |
| Tracking JS | `src/lib/tracking.js` (inlined) | fbclid → `_fbc`, gclid, UTM, visitor id, Pixel. |
| API | `api/*.php` (plain PHP 8.1+, no Composer) | `lead`, `track`, `checkout`, `stripe-webhook`, `order`. |
| Queue worker | `api/cron.php` | Sends CAPI + Klaviyo jobs with exponential backoff. |
| Admin | `admin/index.php` | Orders, Customer Journey, queue. Password from config. |
| DB | `db/schema.mysql.sql` (prod), `db/schema.sqlite.sql` (local/tests) | |
| Tests | `tests/*.spec.ts` (Playwright), `scripts/audit.mjs` | |

Secrets live ONLY in `config.php` (git-ignored). `config.example.php` documents every key.
Never print, log or commit a secret. Never paste one into chat.

## Tracking conventions (non-negotiable)

- `_fbc` format: `fb.1.<ms timestamp>.<fbclid>`. Set once per new fbclid, 90 days, first-party cookie.
- Every browser Pixel event that also goes server-side MUST share `event_id` with the CAPI event:
  - Lead: `event_id` = UUID created in the browser, sent with the form to `/api/lead`.
  - Purchase: `event_id` = our `order_id` (e.g. `PV-000123`), both on the thank-you page and in CAPI.
- PII is hashed (SHA-256, lowercased, trimmed) before it leaves our server. Raw email only goes to Klaviyo.
- All outbound calls (CAPI, Klaviyo) go through the `jobs` table. Never call them inline without a job row – the admin journey reads from it.
- Use `test_event_code` from config while `META_TEST_MODE` is on.
- Order finalisation (`finalize_order`) is idempotent. Webhook and thank-you page may both call it.

## Content & tone

- DE: "du", warm, concrete, no hype. IT: "tu", same tone.
- Health claims: only "unterstützt / supporta", never "heilt / cura / verhindert". Always keep the disclaimer.
- Each breed page needs: hero, intro, 3 joint risks, product + price, dosage, FAQ, hreflang to all markets.
- Price format comes from `Intl.NumberFormat(locale, EUR)`: `19,90 €` in both DE and IT.

## Mandatory checks after every change

```bash
npm run validate   # breeds/*.json schema + every market translated
npm run build      # Astro + bundle PHP into build/
npm run audit      # lang, hreflang pairs, unique titles, price format, canonical – all pages
npm run test:e2e   # Playwright: click → lead → Stripe test payment → event_id/fbc match
```

Do not report a task as done if any of these fail. Paste the summary line of each into your reply.

## Skills

- `/new-breed <slug>` – add a breed (JSON + DE/IT copy) and run the checks.
- `/new-market <code>` – add a market (e.g. `fr`) for all breeds and run the checks.
