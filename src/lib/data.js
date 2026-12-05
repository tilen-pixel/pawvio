// Single source of truth for the page generator: markets/*.json + breeds/*.json.
const marketMods = import.meta.glob('../../markets/*.json', { eager: true, import: 'default' });
const breedMods = import.meta.glob(['../../breeds/*.json', '!../../breeds/_*.json'], { eager: true, import: 'default' });
import risks from '../../breeds/_risks.json';

export const markets = Object.values(marketMods).sort((a, b) => (a.code === 'de' ? -1 : a.code.localeCompare(b.code)));
export const breeds = Object.values(breedMods).sort((a, b) => a.slug.localeCompare(b.slug));
export const defaultMarket = markets[0];
export { risks };

export const breedUrl = (m, slug) => `/${m.code}/${m.breedsPath}/${slug}/`;
export const indexUrl = m => `/${m.code}/`;
export const thankYouUrl = m => `/${m.code}/${m.thankYouPath}/`;

export const fill = (str, vars) => str.replace(/\{(\w+)\}/g, (_, k) => (k in vars ? vars[k] : `{${k}}`));

export const formatPrice = m =>
  new Intl.NumberFormat(m.locale, { style: 'currency', currency: m.price.currency }).format(m.price.amount / 100);

export const snacksPerDay = ([, max]) => (max <= 10 ? 1 : max <= 25 ? 2 : max <= 45 ? 3 : 4);

export const fmtKg = (n, m) => new Intl.NumberFormat(m.locale).format(n);

const esc = s => String(s).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]);
// Like fill(), but HTML-escapes values and wraps {yours}/{name} in <em> for the italic serif accent.
export const fillEm = (str, vars) =>
  str.replace(/\{(\w+)\}/g, (_, k) => (k === 'yours' || k === 'name' ? `<em>${esc(vars[k])}</em>` : esc(vars[k] ?? `{${k}}`)));
