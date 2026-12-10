const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require('playwright');

(async () => {
  const fixture = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
  assert.ok(Number.isInteger(fixture.id) && fixture.id > 0);
  const url = new URL('/', process.argv[3]);
  url.searchParams.set('page_id', String(fixture.id));
  const browser = await chromium.launch({
    ...(process.env.CHROMIUM_PATH ? { executablePath: process.env.CHROMIUM_PATH } : {}),
    args: ['--no-sandbox'],
  });
  try {
    const context = await browser.newContext({ ignoreHTTPSErrors: true });
    const page = await context.newPage();
    const response = await page.goto(url.href);
    assert.equal(response.status(), 200);
    await page.locator('.licensed-script').waitFor({ state: 'attached' });
    await page.waitForFunction(() => document.documentElement.dataset.etchMcpScript === 'licensed');
    console.log('PASS licensed browser executes native Etch JavaScript');
    const disabled = await browser.newContext({ ignoreHTTPSErrors: true, javaScriptEnabled: false });
    const control = await disabled.newPage();
    assert.equal((await control.goto(url.href)).status(), 200);
    await control.locator('.licensed-script').waitFor({ state: 'attached' });
    assert.equal(await control.locator('html').getAttribute('data-etch-mcp-script'), null);
    console.log('PASS licensed browser negative control with JavaScript disabled');
  } finally {
    await browser.close();
  }
})().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
