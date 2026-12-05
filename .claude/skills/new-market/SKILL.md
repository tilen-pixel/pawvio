---
name: new-market
description: Launch a new country/language for all breed pages (e.g. "/new-market fr"): market config, translations for every breed and risk, hreflang, then the full check suite. Use when asked to add a market or language.
---

# /new-market <code>

Goal: `markets/<code>.json` + translations → 25 new pages with hreflang to all existing markets, nothing else changes.

## Steps

1. **Market config** – copy `markets/it.json` to `markets/<code>.json` and set:
   `code`, `locale` (e.g. `fr-FR`), `hreflang`, `country` (ISO-2, used for Klaviyo + CAPI), `breedsPath` (local word: `races`),
   `thankYouPath` (`merci`), `price` (keep EUR cents unless told otherwise).
2. **Translate `ui` and `faq`** – native tone, informal "you" if that's normal for the market (FR: "vous" for D2C is safer – say which you chose).
   Keep placeholders exactly: `{name}`, `{yours}`, `{price}`, `{min}`, `{max}`, `{snacks}`, `{order}`. HTML `<em>` only where the source has it.
3. **Translate shared risks** – add `<code>` to every entry in `breeds/_risks.json`.
4. **Translate every breed** – add `i18n.<code>` (`name`, `yours`, `intro`) to all `breeds/*.json`.
   Use the official local breed name (FCI list). Batch it, but read every `yours` for gender/article.
5. **Legal check** – note in the PR anything market-specific (claims wording, VAT text in `priceNote`, cookie banner text).
6. **Run the checks** – all must pass:
   ```bash
   npm run validate && npm run build && npm run audit && npx playwright test
   ```
   `validate` fails until every breed has the new market; `audit` verifies hreflang is reciprocal across ALL markets.
7. **Add one E2E case** for the new market in `tests/funnel.spec.ts` (copy the `it` entry: path, thank-you regex, consent button text).
8. **Commit**: `Launch market: <code>` with the audit summary line.
