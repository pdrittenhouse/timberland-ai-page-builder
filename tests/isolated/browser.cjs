const fs = require('node:fs');
const assert = require('node:assert/strict');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { chromium } = require('playwright');
const base = process.env.PHASE2_BASE;
const fixture = JSON.parse(fs.readFileSync(process.env.PHASE2_FIXTURE, 'utf8'));
const auth = `Basic ${Buffer.from(`${fixture.user}:${fixture.password}`).toString('base64')}`;
(async () => {
  let count = 0;
  const browser = await chromium.launch({ headless: true, ...(process.env.PHASE2_BROWSER_EXECUTABLE ? { executablePath: process.env.PHASE2_BROWSER_EXECUTABLE } : {}) });
  try {
    for (const [kind, marker] of [['draft', '#fixture-secret'], ['private', '#fixture-private']]) {
      const anonymous = await browser.newContext();
      const hidden = await anonymous.newPage();
      await hidden.goto(`${base}/?p=${fixture[kind]}`);
      assert.equal(await hidden.locator(marker).count(), 0); count++;
      const res = await fetch(`${base}/?rest_route=/taipb/v1/checks/start`, {
        method: 'POST', headers: { Authorization: auth, 'Content-Type': 'application/json' }, body: JSON.stringify({ post_id: fixture[kind] }),
      });
      assert.equal(res.status, 200, await res.clone().text()); count++;
      await res.json();
      const { beginCheck } = await import('../../../framework/tests/visual/wp-queue.mjs');
      // Exercise the actual runner transport against WordPress, not a mocked REST server.
      const validated = await beginCheck(base, auth, fixture[kind]);
      assert.ok(validated.fingerprint); count++;
      await anonymous.addCookies([validated.cookie]);
      const page = await anonymous.newPage();
      const output = await page.goto(base + validated.path);
      assert.equal(output.status(), 200); count++;
      assert.equal(await page.locator(marker).count(), 1); count++;
      const { matchMediaSlots } = require('../../../framework/tests/visual/media-identity.cjs');
      const image = page.locator('picture img');
      await image.waitFor();
      await image.evaluate((img) => img.decode());
      const observed = await image.evaluate((img) => [{ url: img.currentSrc, loaded: img.complete && img.naturalWidth > 0 }]);
      assert.match(observed[0].url, /fixture-32x24\.webp$/); count++;
      assert.deepEqual(matchMediaSlots(validated.media, observed, base).missing, []); count++;
      assert.equal(validated.media.length, 1); count++;
      assert.deepEqual(matchMediaSlots(validated.media, [], base).missing, [fixture.image]); count++;
      assert.equal(await image.evaluate((img) => img.naturalWidth), 32); count++;

      assert.match(output.headers()['cache-control'], /no-store/); count++;
      assert.equal(await page.locator('#wpadminbar').count(), 0); count++;
      const altered = new URL(base + validated.path); altered.searchParams.set('p', String(fixture[kind] + 1));
      assert.equal((await page.goto(altered.href)).status(), 403); count++;
      assert.equal((await page.goto(base + validated.path + '&s=other')).status(), 403); count++;
      const noCookie = await browser.newContext();
      const denied = await noCookie.newPage();
      assert.equal((await denied.goto(base + validated.path)).status(), 403); count++;
      await noCookie.close(); await anonymous.close();
    }
    const { beginCheck } = await import('../../../framework/tests/visual/wp-queue.mjs');
    const framework = path.resolve(__dirname, '../../../framework');
    const output = path.resolve(process.env.PHASE2_OUTPUT);
    for (const kind of ['draft', 'background', 'missing_media']) {
      const ticket = await beginCheck(base, auth, fixture[kind]);
      const config = path.join(output, `media-${kind}.config.cjs`);
      fs.writeFileSync(config, `const { createVisualConfig } = require(${JSON.stringify(path.join(framework, 'tests/visual/config.js'))}); module.exports = createVisualConfig(${JSON.stringify({ baseUrl: base, targets: [{ name: kind, path: ticket.path }], baselineDir: path.join(output, 'unused-baselines') })});`);
      const result = spawnSync(process.execPath, [path.join(framework, 'node_modules/@playwright/test/cli.js'), 'test', '--config', path.join(framework, 'tests/visual/playwright.config.js'), 'generated-media.spec.js', '--reporter=json'], {
        cwd: framework, encoding: 'utf8', timeout: 90000,
        env: { ...process.env, TIMBERLAND_VISUAL_CONFIG: config, TIMBERLAND_GENERATED_READ_ONLY: '1',
          TAIPB_PREVIEW_COOKIE: JSON.stringify(ticket.cookie), TAIPB_MEDIA_EXPECTATIONS: JSON.stringify(ticket.media),
          TAIPB_CHROMIUM_EXECUTABLE: process.env.PHASE2_BROWSER_EXECUTABLE || '' },
      });
      fs.writeFileSync(path.join(output, `media-${kind}.json`), result.stdout || '');
      fs.writeFileSync(path.join(output, `media-${kind}.stderr`), result.stderr || '');
      const report = JSON.parse(result.stdout);
      if (kind === 'missing_media') {
        assert.equal(result.status, 1);
        const text = JSON.stringify(report);
        assert.match(text, /Every expected attachment slot needs an actually loaded exact candidate/);
        assert.equal(report.errors.length, 0);
        assert.equal(report.stats.unexpected, 1);
      } else { assert.equal(result.status, 0, result.stdout + result.stderr); assert.equal(report.stats.expected, 1); }
    }
    console.log(`PASS: ${count} real browser assertions; actual generated-media spec: two positive cases and one targeted missing-output failure`);
  } finally { await browser.close(); }
})().catch((error) => { console.error(error); process.exitCode = 1; });
