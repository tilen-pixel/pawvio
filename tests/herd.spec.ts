import { test, expect } from '@playwright/test';

// The admin "Sheep pen" game: a bot collie always runs behind the sheep that is furthest
// from the gate. If the herding physics or the fence break, the flock never gets penned.
test('sheep pen: a bot collie herds every event into the pen', async ({ page }) => {
  await page.goto('/admin/');
  await page.locator('input[name="password"]').fill(process.env.ADMIN_PASSWORD || 'e2e-admin');
  await page.locator('button').click();
  await page.goto('/admin/?view=herd');
  const box = (await page.locator('#herd canvas').boundingBox())!;
  for (let i = 0; i < 1500; i++) {
    const t = await page.evaluate(() => {
      const s = (document.getElementById('herd') as any).state();
      const loose = s.sheep.filter((q: any) => !q.penned);
      if (!loose.length) return null;
      const gx = s.pen.x - 20, gy = s.H / 2;
      loose.sort((a: any, b: any) => Math.hypot(b.x - gx, b.y - gy) - Math.hypot(a.x - gx, a.y - gy));
      const q = loose[0], dx = q.x - gx, dy = q.y - gy, d = Math.hypot(dx, dy) || 1;
      return { x: q.x + (dx / d) * 70, y: q.y + (dy / d) * 70 };
    });
    if (!t) break;
    await page.mouse.move(box.x + Math.max(5, Math.min(box.width - 5, t.x)), box.y + Math.max(5, Math.min(box.height - 5, t.y)));
    await page.waitForTimeout(30);
  }
  await expect(page.locator('[data-hud]')).toContainText('in the pen in');
  await expect(page.locator('[data-again]')).toBeVisible();
});
