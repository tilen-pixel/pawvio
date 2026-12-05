# Pawvio – od klika na oglas do nakupa

Demo D2C trgovina za izmišljeno znamko **Pawvio** (Gelenk-Snacks, dodatek za sklepe psov, 19,90 €).
Pokaže tri stvari iz vsakdana performance e-commerca:

1. **25 strani pasem × 2 trga (DE, IT) iz ene predloge**: 50 strani s `hreflang`, generirane iz JSON-a.
2. **Sledenje od klika do nakupa brez vtičnikov**: `fbclid → _fbc`, `gclid`, UTM, Meta Pixel + Conversions API
   z deduplikacijo po `event_id`, Klaviyo profil, Stripe Checkout.
3. **Preverjanje namesto zaupanja**: audit vseh strani, Playwright test celotne poti in admin "Customer Journey",
   kjer marketing vidi, ali se ID-ji ujemajo.

## Preizkusi sam (3 minute)

1. Odpri "klik z oglasa": https://pawvio.pixel-aura.si/de/rassen/labrador/?utm_source=meta&utm_campaign=gelenk-labrador&fbclid=PETSTILE1
   (ali katerokoli od 50 strani, npr. [/it/razze/cane-corso/](https://pawvio.pixel-aura.si/it/razze/cane-corso/)).
2. Sprejmi piškotke → v DevTools → Application → Cookies vidiš `_fbc = fb.1.<čas>.PETSTILE1`.
3. Vpiši e-mail v "Gratis Gelenk-Check" → Lead (Pixel + CAPI, isti `event_id`) + Klaviyo profil.
4. "Jetzt bestellen" → Stripe Checkout v **testnem načinu**: kartica `4242 4242 4242 4242`, `12/34`, `123`.
5. Zahvalna stran pokaže številko naročila (`PV-…`), ki je hkrati `event_id` za Meta Purchase.
6. `/admin` (geslo dobiš v prijavi) → **Customer Journey**: tvoj klik → lead → checkout → nakup z vsemi ID-ji
   in preverbo, ali se `fbc` in `event_id` ujemata. **CAPI / Klaviyo queue**: status vsakega klica.

Vse je testno: Stripe sandbox, Meta test event code, nobeno naročilo se ne izvede.

![Stran pasme](docs/labrador-de.png)

## Arhitektura

```mermaid
flowchart LR
  A[Oglas<br/>?fbclid&utm] --> B[Statična stran pasme<br/>Astro]
  B -- soglasje --> C[_fbc, pv_utm, pv_gclid<br/>first-party piškotki]
  B -- Pixel Lead eventID=uuid --> M[(Meta)]
  B -- POST /api/lead --> L[lead.php]
  L --> Q[(jobs)]
  Q -- CAPI Lead, isti event_id --> M
  Q -- profil: breed, country, campaign --> K[(Klaviyo)]
  B -- POST /api/checkout --> CH[checkout.php<br/>naročilo PV-000123 + fbc/UTM]
  CH --> S[Stripe Checkout]
  S -- webhook --> W[stripe-webhook.php]
  S -- redirect --> T[Zahvalna stran]
  T -- GET /api/order --> O[order.php]
  W & O --> F{finalize_order<br/>idempotentno}
  F --> Q
  Q -- CAPI Purchase event_id=order_id --> M
  T -- Pixel Purchase eventID=order_id --> M
  Q -. cron, backoff 1→128 min .-> Q
```

| Del | Tehnologija | Zakaj |
|---|---|---|
| Strani pasem | Astro, statični HTML | hitro, poceni, nič za vdreti; nov trg = en JSON |
| API | čist PHP 8, brez frameworka in Composerja | teče na vsakem deljenem gostovanju (NEOSERV), ~600 vrstic |
| Baza | MySQL (strežnik), SQLite (lokalno, testi) | ista koda, `PDO` |
| Plačila | Stripe Checkout prek REST, brez SDK | PCI ostane pri Stripu |
| Izhodni klici | tabela `jobs` + cron | obiskovalec nikoli ne čaka na Meta/Klaviyo, nič se ne izgubi |

### Pravila sledenja (podrobno v [CLAUDE.md](CLAUDE.md))
- `_fbc = fb.1.<ms>.<fbclid>`, nastavi se šele po soglasju in le ob novem `fbclid`.
- **Lead**: brskalnik ustvari UUID, ga pošlje v Pixel (`eventID`) in na `/api/lead` → CAPI ima isti `event_id`.
- **Purchase**: `event_id = order_id` (`PV-000123`) na zahvalni strani in v CAPI. Zahvalna stran ga sproži samo enkrat (reload-safe).
- Naročilo hrani `fbc/fbp/gclid/UTM` že ob checkoutu, zato je nakup pripisan, tudi če se kupec ne vrne na zahvalno stran.
- Webhook in zahvalna stran kličeta isti idempotentni `finalize_order()`: kdor pride prvi, zmaga.
- E-mail gre v Meta samo kot SHA-256. Brez soglasja: ni `_fbc`, ni klika, ni CAPI, naročilo pa normalno deluje.

## Preverjanje

```bash
npm run validate   # 25 pasem × vsi trgi prevedeni, shema JSON
npm run build      # Astro + PHP v build/
npm run audit      # vse strani: lang, hreflang v obe smeri, canonical, unikatni naslovi, format cene, JSON-LD
npm run test:e2e   # Playwright: klik → soglasje → lead → Stripe → zahvala → primerjava ID-jev prek /admin
```

Zadnji rezultati:

```
✓ 25 breeds × 2 markets (de, it) valid
✓ audit passed: 54 pages (50 breed pages = 25 breeds × 2 markets), hreflang reciprocal, titles unique, price format OK
✓ second ad click: new fbclid replaces _fbc (regression from live test)
✓ de: fbclid → lead → purchase keeps fbc and event_id consistent
✓ it: fbclid → lead → purchase keeps fbc and event_id consistent
✓ declining consent: no _fbc, no CAPI, order still works
```

Isti koraki tečejo v GitHub Actions ob vsakem pushu. Deploy na strežnik se zgodi **samo, če vse prestane**.
Audit je že ujel prave napake (prekratki meta opisi), pregled posnetkov pa slovnico (`deinen Labrador` v imenovalniku, ženski spol pri *Deutsche Dogge*).
Prvi test v živo je v adminu pokazal **„✗ 2 different fbc values“**: Meta Pixel piše `_fbc` na `.pixel-aura.si`, naš JS pa je pisal na `pawvio.pixel-aura.si`, zato je drugi klik prebral star piškotek. Popravek + regresijski test sta v [3d1ed12](../../commit/3d1ed12). Točno za to je Customer Journey zaslon.

### Test v živo (pawvio.pixel-aura.si, 5. 12. 2026)

- Pravi Stripe testni nakup PV-000003: webhook `checkout.session.completed` → 200 OK, naročilo plačano.
- Meta Test Events (TEST17013): Purchase `PV-000003` se pokaže **enkrat** – brskalnik in strežnik (CAPI, status `sent`) sta deduplicirana po `event_id`.
- Strežniški Lead brez brskalniškega para se pokaže kot `Server` → CAPI dostava potrjena.
- Klaviyo profil + dogodek "Gelenk-Check requested": `sent`.

![Meta Test Events](docs/meta-test-events.jpg)

### Customer Journey (admin)

![Customer Journey](docs/admin-journey.png)

`/admin` → Orders, Customer Journey (časovnica klik → lead → checkout → nakup, z vsemi ID-ji in statusom CAPI/Klaviyo
ter preverbo "en fbc čez vso pot" / "event_id match"), čakalna vrsta s ponovnim pošiljanjem.

## Delo z agenti

- [`CLAUDE.md`](CLAUDE.md): arhitektura, pravila sledenja, ton, zdravstvene trditve, obvezni testi.
- [`/new-breed`](.claude/skills/new-breed/SKILL.md): nova pasma = en JSON + prevodi + vsi testi.
- [`/new-market`](.claude/skills/new-market/SKILL.md): nov trg (npr. `fr`) za vse pasme, hreflang se uredi sam, audit preveri.

## Kaj je naredil AI in kaj jaz

> _Osnutek – uredi s svojimi besedami._

**Jaz:** izbira problema (vaš oglas: 25 strani pasem, Italija, klik → dostava), arhitektura in kompromisi
(statično + mali PHP API namesto WP, ker teče na obstoječem gostovanju in je bližje "custom brez vtičnikov"),
pravila sledenja (kaj je `event_id`, kdaj se nastavi `_fbc`, soglasje), dizajn smer, Meta/Stripe/Klaviyo računi,
pregled vsakega koraka in posnetkov, odločitev, kaj test mora dokazati.

**Claude Code:** večina kode (Astro predloga, PHP API, admin, testi, audit), prvi osnutek besedil v DE/IT,
podatki o pasmah, ta README. Vsak commit je šel skozi validate + build + audit + E2E.


## Lokalni zagon

```bash
npm ci
npm run build
PAWVIO_CONFIG=$PWD/tests/config.test.php npm run preview   # http://127.0.0.1:8080/de/  (mock Stripe, CAPI dry run)
```
Admin: `/admin/`, geslo `e2e-admin`. Deploy na NEOSERV: [DEPLOY.md](DEPLOY.md).

---
Pawvio je izmišljena znamka za demonstracijo. Ni pravih naročil, izdelkov ali zdravstvenih trditev.
