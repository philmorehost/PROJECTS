import chromium from '@sparticuz/chromium';
import { chromium as playwright } from 'playwright-core';
import { execFileSync } from 'node:child_process';
import http from 'node:http';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import { brotliDecompressSync } from 'node:zlib';
import { createRequire } from 'node:module';

const dir = path.dirname(fileURLToPath(import.meta.url));
const saasRoot = path.resolve(dir, '../../DGV7.0-SAAS');
const fixture = JSON.parse(
  execFileSync(process.execPath, [path.join(dir, 'run-test.mjs'), 'tests/meridian_render_fixture.php'], {
    encoding: 'utf8',
    maxBuffer: 8 * 1024 * 1024,
  })
);

const mimeTypes = {
  '.css': 'text/css; charset=utf-8',
  '.js': 'application/javascript; charset=utf-8',
  '.svg': 'image/svg+xml',
  '.webp': 'image/webp',
  '.png': 'image/png',
  '.jpg': 'image/jpeg',
  '.jpeg': 'image/jpeg',
  '.html': 'text/html; charset=utf-8',
};

const routes = {
  '/': fixture.personal,
  '/yellow': fixture.personal_yellow,
  '/Business.php': fixture.business,
  '/ReferAndEarn.php': fixture.refer,
  '/Services.php': fixture.services,
  '/Contact.php': fixture.contact,
  '/Developers.php': fixture.developers,
  '/services/airtime.php': fixture.service_airtime,
  '/Privacy.php': fixture.privacy,
};

const server = http.createServer((req, res) => {
  const urlPath = (req.url || '/').split('?')[0];
  if (Object.prototype.hasOwnProperty.call(routes, urlPath)) {
    res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
    res.end(routes[urlPath]);
    return;
  }
  const safePath = path.normalize(urlPath).replace(/^(\.\.(\/|\\|$))+/, '');
  const filePath = path.join(saasRoot, safePath);
  if (filePath.startsWith(saasRoot) && fs.existsSync(filePath) && fs.statSync(filePath).isFile()) {
    const ext = path.extname(filePath).toLowerCase();
    res.writeHead(200, { 'Content-Type': mimeTypes[ext] || 'application/octet-stream' });
    fs.createReadStream(filePath).pipe(res);
    return;
  }
  res.writeHead(404);
  res.end('Not found');
});

await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
const { port } = server.address();
const baseUrl = `http://127.0.0.1:${port}`;

const require = createRequire(import.meta.url);
const libraries = fs.mkdtempSync(path.join(os.tmpdir(), 'meridian-libs-'));
const archive = path.resolve(path.dirname(require.resolve('@sparticuz/chromium')), '../../bin/al2023.tar.br');
fs.writeFileSync(path.join(libraries, 'libs.tar'), brotliDecompressSync(fs.readFileSync(archive)));
execFileSync('tar', ['-xf', path.join(libraries, 'libs.tar'), '-C', libraries]);

const browser = await playwright.launch({
  args: chromium.args,
  executablePath: await chromium.executablePath(),
  headless: true,
  env: { ...process.env, LD_LIBRARY_PATH: path.join(libraries, 'lib') + ':' + (process.env.LD_LIBRARY_PATH || '') },
});

let checks = 0;
try {
  const page = await browser.newPage();
  const pageErrors = [];
  page.on('pageerror', (err) => pageErrors.push(err.message));

  for (const route of ['/', '/yellow', '/Business.php', '/ReferAndEarn.php', '/Services.php', '/Contact.php', '/Developers.php', '/services/airtime.php', '/Privacy.php']) {
    for (const width of [1440, 375]) {
      await page.setViewportSize({ width, height: 900 });
      await page.goto(baseUrl + route, { waitUntil: 'domcontentloaded' });
      await page.waitForTimeout(150);

      const metrics = await page.evaluate(() => {
        const overflow = document.documentElement.scrollWidth > window.innerWidth + 1;
        const rgb = (s) => (s.match(/[\d.]+/g) || []).map(Number);
        const blend = (a, b) => {
          const alpha = a.length > 3 ? a[3] : 1;
          return [0, 1, 2].map((i) => a[i] * alpha + b[i] * (1 - alpha));
        };
        const bgOf = (el) => {
          if (!el) return [5, 5, 7];
          const c = rgb(getComputedStyle(el).backgroundColor);
          return blend(c.length ? c : [0, 0, 0, 0], bgOf(el.parentElement));
        };
        const lum = (a) => {
          const l = a.map((c) => {
            c /= 255;
            return c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
          });
          return 0.2126 * l[0] + 0.7152 * l[1] + 0.0722 * l[2];
        };
        const contrast = (a, b) => {
          const x = lum(a);
          const y = lum(b);
          return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05);
        };

        const primaries = [...document.querySelectorAll('.btn.primary, .btn-dark')];
        const lowContrastButtons = primaries
          .map((el) => {
            const st = getComputedStyle(el);
            const bg = bgOf(el);
            const fg = blend([...rgb(st.color).slice(0, 3), Number(st.opacity)], bg);
            return { text: el.textContent.trim(), ratio: contrast(fg, bg) };
          })
          .filter((r) => r.ratio < 4.5);

        return { overflow, lowContrastButtons, checkedButtons: primaries.length };
      });

      assert.equal(metrics.overflow, false, `${route} at ${width}px overflows horizontally`);
      assert.deepEqual(metrics.lowContrastButtons, [], `${route} at ${width}px low contrast buttons: ${JSON.stringify(metrics.lowContrastButtons)}`);
      checks += 2 + metrics.checkedButtons;
    }
  }

  // Interactive JS checks on Personal landing page
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(baseUrl + '/', { waitUntil: 'load' });
  await page.waitForTimeout(150);
  await page.click('#flipBtn');
  assert.equal(await page.locator('#card3d').evaluate((el) => el.classList.contains('is-flipped')), true, 'card flip toggles .is-flipped');

  // Scroll-driven Goal progress on #vault-ch: scrolling down increases, scrolling up decreases
  await page.evaluate(() => window.scrollTo(0, 0));
  await page.waitForFunction(() => document.getElementById('jarAmt')?.textContent === '₦62,000', null, { timeout: 2000 });
  const initialJarAmt = await page.locator('#jarAmt').textContent();
  assert.equal(initialJarAmt, '₦62,000', 'vault starts at ₦62,000 before scrolling into section');
  const vaultTop = await page.locator('#vault-ch').evaluate((el) => el.getBoundingClientRect().top + window.scrollY);
  await page.evaluate((y) => window.scrollTo(0, y), Math.max(0, vaultTop - 150));
  await page.waitForFunction((prev) => document.getElementById('jarAmt')?.textContent !== prev, initialJarAmt, { timeout: 2000 });
  const scrolledDownJarAmt = await page.locator('#jarAmt').textContent();
  const numOf = (t) => Number(String(t).replace(/[^\d]/g, ''));
  assert.equal(numOf(scrolledDownJarAmt) > numOf(initialJarAmt), true, `scrolling down to #vault-ch increases goal progress (${initialJarAmt} -> ${scrolledDownJarAmt})`);
  await page.evaluate((y) => window.scrollTo(0, y), Math.max(0, vaultTop - 650));
  await page.waitForFunction((prev) => document.getElementById('jarAmt')?.textContent !== prev, scrolledDownJarAmt, { timeout: 2000 });
  const scrolledUpJarAmt = await page.locator('#jarAmt').textContent();
  assert.equal(numOf(scrolledUpJarAmt) < numOf(scrolledDownJarAmt), true, `scrolling up reduces goal progress (${scrolledDownJarAmt} -> ${scrolledUpJarAmt})`);
  checks += 4;

  // Hero order & #topupForm placement + active Personal switcher & Home nav link
  const homeChecks = await page.evaluate(() => {
    const hero = document.getElementById('hero');
    const topup = document.getElementById('topupForm');
    const cross = document.getElementById('cross-border-ch');
    const thumb = document.getElementById('pthumb')?.getBoundingClientRect();
    const pBtn = document.querySelector('#pswitch button[data-w="personal"]')?.getBoundingClientRect();
    const bBtn = document.querySelector('#pswitch button[data-w="business"]')?.getBoundingClientRect();
    const activeNav = document.querySelector('#links a.is-active')?.textContent.trim();
    return {
      world: document.documentElement.getAttribute('data-world'),
      topupInHero: Boolean(hero && topup && hero.contains(topup)),
      heroBeforeCross: Boolean(hero && cross && hero.getBoundingClientRect().top < cross.getBoundingClientRect().top),
      thumbOverPersonal: Boolean(thumb && pBtn && bBtn && Math.abs(thumb.left - pBtn.left) < Math.abs(thumb.left - bBtn.left)),
      activeNav,
    };
  });
  assert.equal(homeChecks.world, 'personal', 'home uses personal world');
  assert.equal(homeChecks.topupInHero, true, '#topupForm is inside #hero');
  assert.equal(homeChecks.heroBeforeCross, true, '#hero renders above #cross-border-ch');
  assert.equal(homeChecks.thumbOverPersonal, true, '#pthumb sits over Personal button on /');
  assert.equal(homeChecks.activeNav, 'Home', 'Home nav link is active on /');
  checks += 5;

  // Interactive 3D Meridian globe & destination corridor sync on #send-ch
  await page.locator('#destChips button[data-destination="new-york"]').click();
  const globeChecks = await page.evaluate(() => {
    const canvas = document.querySelector('#homeGlobe canvas');
    const label = document.getElementById('globeLabel')?.textContent || '';
    const sendBtn = document.getElementById('sendBtn')?.textContent || '';
    return {
      hasCanvas: Boolean(canvas && canvas.width > 0 && canvas.height > 0),
      tabIndex: canvas ? canvas.getAttribute('tabindex') : null,
      label,
      sendBtn,
    };
  });
  assert.equal(globeChecks.hasCanvas, true, '#homeGlobe renders non-empty 3D globe canvas');
  assert.equal(globeChecks.tabIndex, '0', '#homeGlobe canvas is keyboard-focusable');
  assert.equal(globeChecks.label.includes('New York'), true, '#globeLabel updates to New York');
  assert.equal(globeChecks.sendBtn.includes('New York'), true, '#sendBtn updates to New York');
  checks += 4;

  // Interactive chapter switch & Business switcher pill/nav active state on Business Dark page
  await page.goto(baseUrl + '/Business.php', { waitUntil: 'domcontentloaded' });
  await page.waitForTimeout(400);
  const bizChecks = await page.evaluate(() => {
    const thumb = document.getElementById('pthumb')?.getBoundingClientRect();
    const pBtn = document.querySelector('#pswitch button[data-w="personal"]')?.getBoundingClientRect();
    const bBtn = document.querySelector('#pswitch button[data-w="business"]')?.getBoundingClientRect();
    const activeNav = document.querySelector('#links a.is-active')?.textContent.trim();
    const bizChecked = document.querySelector('#pswitch button[data-w="business"]')?.getAttribute('aria-checked');
    return {
      world: document.documentElement.getAttribute('data-world'),
      bizChecked,
      thumbOverBusiness: Boolean(thumb && pBtn && bBtn && Math.abs(thumb.left - bBtn.left) < Math.abs(thumb.left - pBtn.left)),
      activeNav,
    };
  });
  assert.equal(bizChecks.world, 'business', 'Business.php uses business world');
  assert.equal(bizChecks.bizChecked, 'true', 'Business switcher radio is checked');
  assert.equal(bizChecks.thumbOverBusiness, true, '#pthumb slides over Business button on Business.php');
  assert.equal(bizChecks.activeNav, 'Business', 'Business nav link is active on Business.php');

  await page.locator('#bstory .bs-rail button').nth(2).click();
  const thirdActive = await page.locator('#bstory .bs-ch').nth(2).evaluate((el) => el.classList.contains('is-active'));
  assert.equal(thirdActive, true, 'business chapter rail activates clicked chapter');
  checks += 5;

  // Mobile sheet menu check
  await page.setViewportSize({ width: 375, height: 812 });
  await page.goto(baseUrl + '/', { waitUntil: 'domcontentloaded' });
  await page.click('#menuBtn');
  const sheetOpen = await page.locator('#sheet').evaluate((el) => !el.hidden);
  assert.equal(sheetOpen, true, 'mobile menuBtn opens #sheet');
  checks += 1;

  assert.deepEqual(pageErrors, [], `JS pageerrors detected: ${JSON.stringify(pageErrors)}`);
  console.log(`${checks} Meridian-1 Chromium browser checks passed (zero JS errors, zero overflow, contrast & interactions verified).`);
} finally {
  await browser.close();
  server.close();
  fs.rmSync(libraries, { recursive: true, force: true });
}
