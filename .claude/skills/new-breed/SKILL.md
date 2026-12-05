---
name: new-breed
description: Add a dog breed landing page for every market (JSON + localized copy) and prove it with the full check suite. Use when asked for a new breed page, e.g. "/new-breed beagle".
---

# /new-breed <slug>

Goal: one new file `breeds/<slug>.json` → one new page per market, with no template changes.

## Steps

1. **Check it doesn't exist**: `ls breeds/<slug>.json`. Slug = lowercase ASCII, hyphens, German-friendly (`deutscher-schaeferhund`, not `german-shepherd`).
2. **Research the breed** (web search, 2+ sources, prefer vet / breed club sources): typical adult weight range, activity level,
   the 3 most relevant joint issues. Pick risks ONLY from the keys in `breeds/_risks.json`. If a breed truly needs a new risk,
   add it to `_risks.json` with text for every market first.
3. **Write the JSON** – copy the shape of `breeds/labrador.json`:
   - `size`: toy | small | medium | large | giant; `weightKg`: [min, max]; `activity`: low | medium | high
   - `i18n.<market>` for EVERY file in `markets/`: `name` (local breed name), `yours` (accusative with possessive:
     DE "deinen Beagle" / "deine Dogge", IT "il tuo Beagle"), `intro` (2 sentences, tone per CLAUDE.md, no health claims).
4. **Run the checks** (all must pass – do not hand back until they do):
   ```bash
   npm run validate && npm run build && npm run audit && npx playwright test
   ```
5. **Read your page** in `build/<market>/<path>/<slug>/index.html` for every market: grammar of `{yours}` in hero, FAQ and lead form.
6. **Commit**: `Add breed: <Name> (<markets>)` and paste the audit summary line in the commit body.

## Rules
- Never "heilt / verhindert / cura / previene". "unterstützt / supporta" is fine.
- Don't touch the template to fit one breed. If the copy doesn't fit, fix the data.
