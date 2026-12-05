// Validates breeds/*.json against the schema the template expects and checks
// that every breed is translated for every market in markets/*.json.
import { readdirSync, readFileSync } from 'node:fs';
import { photos } from '../src/lib/photos.js';

const markets = readdirSync('markets').filter(f => f.endsWith('.json')).map(f => JSON.parse(readFileSync(`markets/${f}`, 'utf8')));
const risks = JSON.parse(readFileSync('breeds/_risks.json', 'utf8'));
const SIZES = ['toy', 'small', 'medium', 'large', 'giant'];
const ACT = ['low', 'medium', 'high'];
const errors = [];
const files = readdirSync('breeds').filter(f => f.endsWith('.json') && !f.startsWith('_'));

for (const f of files) {
  const b = JSON.parse(readFileSync(`breeds/${f}`, 'utf8'));
  const e = m => errors.push(`${f}: ${m}`);
  if (b.slug + '.json' !== f) e('slug must match file name');
  if (!/^[a-z0-9-]+$/.test(b.slug)) e('slug must be [a-z0-9-]');
  if (!photos[b.slug]) e('no photo in src/lib/photos.js');
  if (!SIZES.includes(b.size)) e(`size must be one of ${SIZES}`);
  if (!ACT.includes(b.activity)) e(`activity must be one of ${ACT}`);
  if (!Array.isArray(b.weightKg) || b.weightKg.length !== 2 || b.weightKg[0] >= b.weightKg[1]) e('weightKg must be [min,max]');
  if (!Array.isArray(b.risks) || b.risks.length !== 3) e('exactly 3 risks');
  for (const r of b.risks || []) if (!risks[r]) e(`unknown risk ${r}`);
  for (const m of markets) {
    const t = b.i18n?.[m.code];
    if (!t) { e(`missing i18n.${m.code}`); continue; }
    for (const k of ['name', 'yours', 'intro']) if (!t[k]?.trim()) e(`i18n.${m.code}.${k} empty`);
    for (const r of b.risks || []) if (!risks[r]?.[m.code]) e(`risk ${r} not translated to ${m.code}`);
  }
}
if (errors.length) { console.error(errors.join('\n')); console.error(`\n✗ ${errors.length} problem(s)`); process.exit(1); }
console.log(`✓ ${files.length} breeds × ${markets.length} markets (${markets.map(m => m.code).join(', ')}) valid`);
