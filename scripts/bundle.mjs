// Assemble the deployable web root in build/: Astro output + PHP API + admin + data the API reads.
import { cpSync, rmSync, mkdirSync } from 'node:fs';
rmSync('build', { recursive: true, force: true });
mkdirSync('build');
cpSync('dist', 'build', { recursive: true });
for (const d of ['api', 'admin', 'markets', 'breeds', 'db']) cpSync(d, `build/${d}`, { recursive: true });
cpSync('scripts/router.php', 'build/router.php');
cpSync('config.example.php', 'build/config.example.php');
console.log('✓ build/ ready (static pages + api + admin)');
