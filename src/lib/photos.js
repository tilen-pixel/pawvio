// Breed photos from Unsplash (free licence, https://unsplash.com/license), served by the Unsplash CDN.
// Every id was checked visually on a contact sheet. One entry per breed; scripts/audit.mjs fails if one is missing.
export const photos = {
  'australian-shepherd': '1770345629583-01333c1c31b0',
  'beagle': '1543466835-00a7907e9de1',
  'berner-sennenhund': '1560603065-d99d67c6efe5',
  'bernhardiner': '1612599170017-de8c11bd5c21',
  'border-collie': '1568393691080-d016376b767d',
  'boxer': '1558349699-1e1c38c05eeb',
  'cane-corso': '1763922814466-c40cb9c6cdc4',
  'cavalier-king-charles': '1613210609371-455e3aa5fb8c',
  'chihuahua': '1610041518868-f9284e7eecfe',
  'dackel': '1763672060269-80a958aa3bdb',
  'deutsche-dogge': '1645395538294-40059d468340',
  'deutscher-schaeferhund': '1621951714307-0f9b8070a9b0',
  'dobermann': '1615347657696-0144a9249d9b',
  'franzoesische-bulldogge': '1521907236370-15adf2297445',
  'golden-retriever': '1783441286721-893acb9a5a46',
  'husky': '1608263150223-d8afbed6f746',
  'jack-russell': '1765064519115-c7cfa6fdc858',
  'labrador': '1524401033441-e87cab019093',
  'mops': '1535909339361-ef56e179d637',
  'neufundlaender': '1742007019876-1de27c7d70a6',
  'pudel': '1605244863941-3a3ed921c60d',
  'rhodesian-ridgeback': '1614153795460-7efa50764892',
  'rottweiler': '1665333354010-050f08f35907',
  'weimaraner': '1607810487891-f41ece2349df',
  'yorkshire-terrier': '1526440847959-4e38e7f00b04',
};

const base = id => `https://images.unsplash.com/photo-${id}?auto=format&q=70&fit=crop`;
/** src + srcset for a crop with the given aspect ratio (w/h). */
export function photo(slug, ratio = 4 / 5, widths = [480, 760, 1100]) {
  const id = photos[slug];
  if (!id) return null;
  const at = w => `${base(id)}&w=${w}&h=${Math.round(w / ratio)}`;
  return { src: at(widths[1]), srcset: widths.map(w => `${at(w)} ${w}w`).join(', ') };
}
