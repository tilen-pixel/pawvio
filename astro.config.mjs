import { defineConfig } from 'astro/config';

export default defineConfig({
  site: process.env.SITE_URL || 'https://pawvio.pixel-aura.si',
  trailingSlash: 'always',
  build: { format: 'directory' },
});
