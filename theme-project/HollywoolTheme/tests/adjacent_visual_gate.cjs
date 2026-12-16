const { chromium } = require('playwright');
const AxeBuilder = require('@axe-core/playwright').default;
const fs = require('fs');

const target = process.env.HW_LIVE_TARGET;
const output = process.env.HW_EVIDENCE_DIR;
if (!target || !output) throw new Error('HW_LIVE_TARGET and HW_EVIDENCE_DIR are required');

(async () => {
  fs.mkdirSync(output, { recursive: true });
  const browser = await chromium.launch({ headless: true });
  const discovery = await browser.newPage();
  await discovery.goto(target, { waitUntil: 'networkidle' });
  const productPath = await discovery.locator('.hw-home-v033-product-action').first().getAttribute('href');
  await discovery.close();
  const surfaces = [['plp', '/Yarn/'], ['pdp', productPath], ['cart', '/checkout/cart'], ['de', '/de/']];
  const summary = [];
  for (const [name, path] of surfaces) {
    for (const [width, height] of [[1440, 900], [390, 844]]) {
      const context = await browser.newContext({ viewport: { width, height }, isMobile: width < 500, hasTouch: width < 500 });
      const page = await context.newPage();
      const response = await page.goto(new URL(path, target).toString(), { waitUntil: 'networkidle', timeout: 30000 });
      await page.locator('.header-main').waitFor({ state: 'visible' });
      const metrics = await page.evaluate(() => ({
        logo: document.querySelector('.header-logo-main-img')?.src || null,
        overflow: Math.max(document.body.scrollWidth, document.documentElement.scrollWidth) - document.documentElement.clientWidth,
        freeTheme: document.documentElement.classList.contains('freetheme') || document.body.classList.contains('freetheme'),
        mainText: document.querySelector('main')?.innerText?.trim().slice(0, 120) || '',
        footerContentVisible: [...document.querySelectorAll('.footer-column-content')].filter(el => el.getClientRects().length && getComputedStyle(el).visibility !== 'hidden').length,
        footerPlusVisible: [...document.querySelectorAll('.icon-footer-plus')].filter(el => el.getClientRects().length && getComputedStyle(el).visibility !== 'hidden').length,
        footerMinusVisible: [...document.querySelectorAll('.icon-footer-minus')].filter(el => el.getClientRects().length && getComputedStyle(el).visibility !== 'hidden').length,
        cookieActionsClipped: [...document.querySelectorAll('.cookie-permission-actions .btn')].some(el => el.scrollWidth > el.clientWidth + 1),
        descriptionHeadingGap: (() => {
          const heading = document.querySelector('.product-detail-description-text h2, .product-detail-description-text h3');
          const paragraph = heading?.nextElementSibling;
          if (!heading || !paragraph) return null;
          return Math.round(paragraph.getBoundingClientRect().top - heading.getBoundingClientRect().bottom);
        })(),
        descriptionPreviewVisible: (() => {
          const preview = document.querySelector('.product-detail-tab-preview');
          return Boolean(preview?.getClientRects().length && getComputedStyle(preview).visibility !== 'hidden');
        })(),
      }));
      const axe = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
      await page.screenshot({ path: `${output}/${name}-${width}.png`, fullPage: true });
      summary.push({ name, width, path, http: response?.status(), violations: axe.violations.map(v => `${v.id}:${v.nodes.length}`), ...metrics });
      await context.close();
    }
  }
  await browser.close();
  fs.writeFileSync(`${output}/summary.json`, JSON.stringify(summary, null, 2));
  console.log(JSON.stringify(summary, null, 2));
  process.exit(summary.every(item =>
    item.http === 200 &&
    item.logo?.includes('hollywool-wordmark') &&
    item.overflow <= 1 &&
    !item.freeTheme &&
    item.mainText &&
    item.violations.length === 0 &&
    !item.cookieActionsClipped &&
    (item.width >= 768 || item.footerMinusVisible === 0) &&
    (item.name !== 'pdp' || item.descriptionHeadingGap === null || item.descriptionHeadingGap >= 8) &&
    (item.name !== 'pdp' || item.width >= 768 || !item.descriptionPreviewVisible)
  ) ? 0 : 1);
})();
