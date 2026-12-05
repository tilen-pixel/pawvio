// Audits every generated page: lang, hreflang pairs (reciprocal + x-default), canonical,
// unique <title>/<meta description>, price format, H1, JSON-LD. Exit 1 on any problem.
// Usage: node scripts/audit.mjs build
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, sep } from 'node:path';

const root = process.argv[2] || 'build';
const markets = readdirSync('markets').filter(f => f.endsWith('.json')).map(f => JSON.parse(readFileSync(`markets/${f}`, 'utf8')));
const breeds = readdirSync('breeds').filter(f => f.endsWith('.json') && !f.startsWith('_')).map(f => f.replace('.json', ''));

const walk = d => readdirSync(d).flatMap(f => { const p = join(d, f); return statSync(p).isDirectory() ? walk(p) : p.endsWith('index.html') ? [p] : []; });
const pages = walk(root)
  .map(f => ({ file: f, url: '/' + f.slice(root.length + 1).split(sep).join('/').replace(/index\.html$/, '') }))
  .filter(p => p.url !== '/'); // root redirect page

const attr = (tag, name) => (tag.match(new RegExp(`${name}="([^"]*)"`)) || [])[1];
const problems = [];
const titles = new Map(), descs = new Map();
const hreflangMap = new Map(); // url -> {hreflang: absUrl}
let breedPages = 0;

for (const p of pages) {
  const html = readFileSync(p.file, 'utf8');
  const bad = m => problems.push(`${p.url}: ${m}`);
  const code = p.url.split('/')[1];
  const market = markets.find(m => m.code === code);
  if (!market) { bad('page outside any market'); continue; }

  const lang = (html.match(/<html[^>]*\slang="([^"]+)"/) || [])[1];
  if (lang !== market.code) bad(`lang="${lang}" expected "${market.code}"`);

  const title = (html.match(/<title>([^<]*)<\/title>/) || [])[1];
  if (!title) bad('missing <title>'); else (titles.get(title) || titles.set(title, []).get(title)).push(p.url);
  const desc = attr((html.match(/<meta name="description"[^>]*>/) || [''])[0], 'content');
  const noindex = /<meta name="robots" content="noindex"/.test(html);
  if (noindex) { /* thank-you pages: not indexed, description irrelevant */ }
  else if (!desc || desc.length < 50 || desc.length > 170) bad(`meta description length ${desc?.length ?? 0} (want 50–170)`);
  else (descs.get(desc) || descs.set(desc, []).get(desc)).push(p.url);

  const canonical = attr((html.match(/<link rel="canonical"[^>]*>/) || [''])[0], 'href');
  if (!canonical || new URL(canonical).pathname !== p.url) bad(`canonical ${canonical} ≠ ${p.url}`);

  const alts = {};
  for (const tag of html.match(/<link rel="alternate"[^>]*>/g) || []) alts[attr(tag, 'hreflang')] = attr(tag, 'href');
  for (const m of markets) if (!alts[m.hreflang]) bad(`missing hreflang ${m.hreflang}`);
  if (!alts['x-default']) bad('missing hreflang x-default');
  if (alts[market.hreflang] && new URL(alts[market.hreflang]).pathname !== p.url) bad('hreflang self-reference does not point to itself');
  hreflangMap.set(p.url, alts);

  if ((html.match(/<h1[\s>]/g) || []).length !== 1) bad('must have exactly one <h1>');

  const isBreed = new RegExp(`^/${market.code}/${market.breedsPath}/[a-z0-9-]+/$`).test(p.url);
  if (isBreed) {
    breedPages++;
    const price = (html.match(/data-testid="price">([^<]*)</) || [])[1];
    if (!/^\d{1,3},\d{2} €$/.test(price || '')) bad(`price "${price}" not in "19,90 €" format`);
    if (!html.includes('data-action="lead"')) bad('lead form missing');
    if (!html.includes('data-action="checkout"')) bad('checkout button missing');
    const ld = (html.match(/<script type="application\/ld\+json">([\s\S]*?)<\/script>/) || [])[1];
    try { const j = JSON.parse(ld); if (!j['@graph']?.some(n => n['@type'] === 'Product')) bad('JSON-LD without Product'); } catch { bad('JSON-LD missing/invalid'); }
    if (/\{(name|yours|price|min|max|snacks)\}/.test(html)) bad('unfilled template placeholder');
  }
}

// Reciprocal hreflang: if A says B is its it-IT version, B must say A is its de-DE version.
for (const [url, alts] of hreflangMap) {
  for (const m of markets) {
    const target = alts[m.hreflang] && new URL(alts[m.hreflang]).pathname;
    if (!target) continue;
    const back = hreflangMap.get(target);
    if (!back) { problems.push(`${url}: hreflang ${m.hreflang} → ${target} does not exist`); continue; }
    const selfMarket = markets.find(x => x.code === url.split('/')[1]);
    if (new URL(back[selfMarket.hreflang]).pathname !== url) problems.push(`${url}: ${target} does not link back`);
  }
}
for (const [t, urls] of titles) if (urls.length > 1) problems.push(`duplicate title "${t}": ${urls.join(', ')}`);
for (const [d, urls] of descs) if (urls.length > 1) problems.push(`duplicate description on ${urls.join(', ')}`);

const expected = breeds.length * markets.length;
if (breedPages !== expected) problems.push(`expected ${expected} breed pages, found ${breedPages}`);

if (problems.length) {
  console.error(problems.join('\n'));
  console.error(`\n✗ audit failed: ${problems.length} problem(s) on ${pages.length} pages`);
  process.exit(1);
}
console.log(`✓ audit passed: ${pages.length} pages (${breedPages} breed pages = ${breeds.length} breeds × ${markets.length} markets), hreflang reciprocal, titles unique, price format OK`);
