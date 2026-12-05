import { test, expect, Page } from '@playwright/test';

// Full funnel: ad click (fbclid + UTM) → consent → Lead → Stripe test payment → thank-you.
// Then reads the server-side journey and asserts that browser and server agree on
// fbc and event_id for every event Meta has to deduplicate.

const ADMIN_PASSWORD = process.env.ADMIN_PASSWORD || 'e2e-admin';

async function browserEvents(page: Page) {
  return page.evaluate(() => (window as any).__pawvioEvents as { name: string; eventID: string | null; params: any }[]);
}

async function payWithStripe(page: Page, email: string) {
  await page.waitForURL(/mock-stripe|checkout\.stripe\.com/, { timeout: 30_000 });
  if (page.url().includes('mock-stripe')) {
    const f = page.locator('input[name="email"]');
    if (!(await f.inputValue())) await f.fill(email);
    await page.getByTestId('mock-pay').click();
    return;
  }
  // Real Stripe Checkout (test mode)
  const emailField = page.locator('#email');
  if (await emailField.isVisible().catch(() => false)) await emailField.fill(email);
  await page.locator('#cardNumber').fill('4242 4242 4242 4242');
  await page.locator('#cardExpiry').fill('12 / 34');
  await page.locator('#cardCvc').fill('123');
  await page.locator('#billingName').fill('Pawvio Test');
  const zip = page.locator('#billingPostalCode');
  if (await zip.isVisible().catch(() => false)) await zip.fill('10115');
  await page.locator('button[type="submit"], .SubmitButton').first().click();
}

for (const m of [
  { code: 'de', path: '/de/rassen/labrador/', thanks: /\/de\/danke\//, consent: 'Akzeptieren' },
  { code: 'it', path: '/it/razze/cane-corso/', thanks: /\/it\/grazie\//, consent: 'Accetto' },
]) {
  test(`${m.code}: fbclid → lead → purchase keeps fbc and event_id consistent`, async ({ page, context }) => {
    const fbclid = `E2E${m.code.toUpperCase()}${Date.now()}`;
    const campaign = `gelenk-${m.code}-e2e`;
    const email = `e2e+${fbclid.toLowerCase()}@pixel-aura.si`;

    // 1. Ad click
    await page.goto(`${m.path}?utm_source=meta&utm_medium=paid&utm_campaign=${campaign}&fbclid=${fbclid}`);
    expect((await context.cookies()).find(c => c.name === '_fbc'), 'no _fbc before consent').toBeUndefined();

    // 2. Consent → _fbc cookie in Meta's format
    await page.getByRole('button', { name: m.consent }).click();
    await expect.poll(async () => (await context.cookies()).find(c => c.name === '_fbc')?.value).toMatch(new RegExp(`^fb\\.1\\.\\d{13}\\.${fbclid}$`));
    const fbc = (await context.cookies()).find(c => c.name === '_fbc')!.value;
    const vid = (await context.cookies()).find(c => c.name === 'pv_vid')!.value;

    // 3. Lead
    await page.locator('form[data-action="lead"] input[name="email"]').fill(email);
    await page.locator('form[data-action="lead"] input[name="consent"]').check();
    await page.locator('form[data-action="lead"] button[type="submit"]').click();
    await expect(page.locator('[data-role="lead-ok"]')).toBeVisible();
    const lead = (await browserEvents(page)).find(e => e.name === 'Lead')!;
    expect(lead.eventID).toMatch(/^[0-9a-f-]{36}$/);

    // 4. Checkout + payment
    await page.locator('[data-action="checkout"]').click();
    await payWithStripe(page, email);

    // 5. Thank-you page fires Purchase with eventID = order id
    await page.waitForURL(m.thanks, { timeout: 60_000 });
    const status = page.locator('[data-role="thankyou-status"][data-order]');
    await expect(status).toBeVisible({ timeout: 30_000 });
    const orderId = await status.getAttribute('data-order');
    expect(orderId).toMatch(/^PV-\d{6}$/);
    const purchase = (await browserEvents(page)).find(e => e.name === 'Purchase')!;
    expect(purchase.eventID).toBe(orderId);
    expect(purchase.params.value).toBe(19.9);

    // Reload must not fire a second Purchase
    await page.reload();
    await expect(page.locator('[data-role="thankyou-status"][data-order]')).toBeVisible();
    expect((await browserEvents(page)).filter(e => e.name === 'Purchase')).toHaveLength(0);

    // 6. Server side: read the journey from /admin
    const admin = await context.newPage();
    await admin.goto('/admin/');
    await admin.locator('input[name="password"]').fill(ADMIN_PASSWORD);
    await admin.locator('button').click();
    await admin.waitForURL(/\/admin\/?$/);
    // Purchase CAPI is queued on payment; give the webhook a moment on real Stripe
    let journey: any;
    await expect.poll(async () => {
      const r = await admin.request.get(`/admin/?view=journey&visitor=${vid}&format=json`);
      journey = await r.json();
      return journey.jobs.filter((j: any) => j.channel === 'meta').map((j: any) => j.event_name).sort().join(',');
    }, { timeout: 30_000 }).toBe('Lead,Purchase');

    const types = journey.events.map((e: any) => e.type);
    expect(types).toEqual(expect.arrayContaining(['click', 'lead', 'checkout', 'purchase']));

    const capiLead = journey.jobs.find((j: any) => j.channel === 'meta' && j.event_name === 'Lead');
    const capiPurchase = journey.jobs.find((j: any) => j.channel === 'meta' && j.event_name === 'Purchase');
    const klaviyo = journey.jobs.find((j: any) => j.channel === 'klaviyo');

    // Dedup keys: browser eventID === server event_id
    expect(capiLead.payload.event_id).toBe(lead.eventID);
    expect(capiPurchase.payload.event_id).toBe(orderId);
    // Same fbc everywhere
    for (const e of journey.events) expect(e.fbc, `fbc on ${e.type}`).toBe(fbc);
    expect(capiLead.payload.user_data.fbc).toBe(fbc);
    expect(capiPurchase.payload.user_data.fbc).toBe(fbc);
    expect(journey.orders[0].fbc).toBe(fbc);
    // Attribution + PII handling
    expect(journey.events.find((e: any) => e.type === 'click').utm_campaign).toBe(campaign);
    expect(capiPurchase.payload.user_data.em[0]).toMatch(/^[a-f0-9]{64}$/);
    expect(JSON.stringify(capiPurchase.payload)).not.toContain(email);
    expect(capiPurchase.payload.custom_data).toMatchObject({ value: 19.9, currency: 'EUR' });
    // Klaviyo profile properties
    expect(klaviyo.payload.properties).toMatchObject({ breed: m.path.split('/')[3], country: m.code.toUpperCase(), campaign });
    // Every outbound job went out (or dry_run locally)
    for (const j of journey.jobs) expect(['sent', 'dry_run'], `${j.channel} ${j.event_name}`).toContain(j.status);

    test.info().annotations.push({ type: 'ids', description: `fbc=${fbc} lead_event_id=${lead.eventID} order=${orderId}` });
  });
}

test('declining consent: no _fbc, no CAPI, order still works', async ({ page, context }) => {
  await page.goto('/de/rassen/dackel/?utm_source=meta&fbclid=NOCONSENT1');
  await page.getByRole('button', { name: 'Nur notwendige' }).click();
  expect((await context.cookies()).find(c => c.name === '_fbc')).toBeUndefined();
  await page.locator('[data-action="checkout"]').click();
  await payWithStripe(page, 'noconsent@pixel-aura.si');
  await page.waitForURL(/\/de\/danke\//, { timeout: 60_000 });
  await expect(page.locator('[data-role="thankyou-status"][data-order]')).toBeVisible({ timeout: 30_000 });
  expect((await context.cookies()).find(c => c.name === '_fbc')).toBeUndefined();
  const vid = await page.evaluate(() => JSON.parse(sessionStorage.getItem('pv_vid') || 'null'));
  expect(vid).toBeTruthy();
  await page.goto('/admin/');
  await page.locator('input[name="password"]').fill(ADMIN_PASSWORD);
  await page.locator('button').click();
  const journey = await (await page.request.get(`/admin/?view=journey&visitor=${vid}&format=json`)).json();
  expect(journey.orders[0]).toMatchObject({ status: 'paid', fbc: null });
  expect(journey.jobs.filter((j: any) => j.channel === 'meta')).toHaveLength(0);
  expect(journey.events.map((e: any) => e.type)).not.toContain('click');
});

test('second ad click: new fbclid replaces _fbc and the click is logged with the NEW fbc', async ({ page, context }) => {
  // Regression: on the live site a second click was logged with the first click's _fbc.
  await page.goto('/de/rassen/boxer/?utm_source=meta&utm_campaign=first&fbclid=CLICKONE');
  await page.getByRole('button', { name: 'Akzeptieren' }).click();
  await expect.poll(async () => (await context.cookies()).filter(c => c.name === '_fbc').map(c => c.value)).toEqual([expect.stringMatching(/\.CLICKONE$/)]);
  await page.goto('/de/rassen/boxer/?utm_source=meta&utm_campaign=second&fbclid=CLICKTWO');
  await expect.poll(async () => (await context.cookies()).filter(c => c.name === '_fbc').map(c => c.value)).toEqual([expect.stringMatching(/\.CLICKTWO$/)]);
  const vid = (await context.cookies()).find(c => c.name === 'pv_vid')!.value;

  await page.goto('/admin/');
  await page.locator('input[name="password"]').fill(ADMIN_PASSWORD);
  await page.locator('button').click();
  let clicks: any[] = [];
  await expect.poll(async () => {
    const j = await (await page.request.get(`/admin/?view=journey&visitor=${vid}&format=json`)).json();
    clicks = j.events.filter((e: any) => e.type === 'click');
    return clicks.length;
  }).toBe(2);
  expect(clicks[0].fbc).toMatch(/\.CLICKONE$/);
  expect(clicks[1].fbc).toMatch(/\.CLICKTWO$/);
  expect(clicks[1].utm_campaign).toBe('second');
  for (const c of clicks) expect(c.data).not.toContain('fbc_mismatch');
});
