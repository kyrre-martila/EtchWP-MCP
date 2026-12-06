const assert = require('node:assert/strict');
const fs = require('node:fs');
const https = require('node:https');
const path = require('node:path');
const { chromium } = require('playwright');

let stage = 'setup';
(async () => {
  // Ephemeral credentials are supplied by the disposable fixture, never printed.
  const config = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
  let closeCallback = async () => {};
  stage = 'browser launch';
  const browser = await chromium.launch({
    ...(process.env.CHROMIUM_PATH ? { executablePath: process.env.CHROMIUM_PATH } : {}),
    args: ['--no-sandbox'],
  });
  try {
    stage = 'browser context';
    const context = await browser.newContext({ ignoreHTTPSErrors: true });
    const page = await context.newPage();
    const fixtureRoot = path.dirname(process.argv[2]);
    const hits = [];
    const callbackServer = https.createServer({
      key: fs.readFileSync(path.join(fixtureRoot, 'callback.key')),
      cert: fs.readFileSync(path.join(fixtureRoot, 'callback.crt')),
    }, (request, response) => {
      if (!request.url.startsWith('/callback?')) {
        response.writeHead(204);
        response.end();
        return;
      }
      hits.push({ url: request.url, method: request.method });
      response.writeHead(200, { 'Content-Type': 'text/html' });
      response.end('<p>Callback reached</p>');
    });
    await new Promise(resolve => callbackServer.listen(0, '127.0.0.1', resolve));
    closeCallback = () => new Promise(resolve => callbackServer.close(resolve));
    const callbackOrigin = 'https://127.0.0.1:' + callbackServer.address().port;
    const callback = callbackOrigin + '/callback?keep=1';
    stage = 'callback registration';
    const registration = await context.request.post(config.base + '/wp-json/etchwp-mcp-oauth/v1/register', {
      data: { redirect_uris: [callback], token_endpoint_auth_method: 'none' },
    });
    assert.equal(registration.status(), 201);
    const client = await registration.json();
    stage = 'WordPress login';
    await page.goto(config.base + '/wp-login.php');
    await page.locator('#user_login').fill(config.login);
    await page.locator('#user_pass').fill(config.password);
    await Promise.all([page.waitForURL('**/wp-admin/**'), page.locator('#wp-submit').click()]);
    const params = new URLSearchParams({
      action: 'etchwp_mcp_authorize', client_id: client.client_id, redirect_uri: callback,
      response_type: 'code', resource: config.base + '/wp-json/mcp/mcp-adapter-default-server',
      scope: 'mcp', state: 'browser-state', code_challenge_method: 'S256', code_challenge: 'a'.repeat(43),
    });
    const authorization = config.base + '/wp-admin/admin-post.php?' + params;
    const policy = "form-action 'self' " + callbackOrigin + ";";
    // Negative control: the old document policy must block a real browser redirect.
    await page.route('**/wp-admin/admin-post.php?**', async route => {
      const response = await route.fetch();
      const headers = { ...response.headers() };
      headers['content-security-policy'] = headers['content-security-policy']
        .replace(' ' + callbackOrigin, '');
      await route.fulfill({ response, headers });
    }, { times: 1 });
    stage = 'negative control consent';
    await page.goto(authorization);
    const blockedFields = await page.locator('form').evaluate(form => Object.fromEntries(new FormData(form)));
    const blocked = page.waitForEvent('console', {
      predicate: message => /form-action/.test(message.text()), timeout: 10000,
    });
    await page.locator('button[value="allow"]').click();
    await blocked;
    assert.equal(hits.length, 0);
    const blockedReplay = await context.request.post(config.base + '/wp-admin/admin-post.php', {
      form: { ...blockedFields, decision: 'allow' }, maxRedirects: 0,
    });
    assert.equal(blockedReplay.status(), 403);
    assert.equal(blockedReplay.headers()['x-etchwp-oauth-reason'], 'consent_unavailable');
    console.log('PASS browser negative control: self-only CSP blocks callback');

    for (const decision of ['allow', 'deny']) {
      stage = decision + ' consent page';
      const response = await page.goto(authorization);
      assert.equal(response.status(), 200);
      assert.ok(response.headers()['content-security-policy'].includes(policy));
      stage = decision + ' form fields';
      const fields = await page.locator('form').evaluate(form => Object.fromEntries(new FormData(form)));
      stage = decision + ' callback navigation';
      const postResponse = page.waitForResponse(r => r.request().method() === 'POST');
      await Promise.all([
        page.waitForURL(url => url.origin === callbackOrigin),
        page.locator('button[value="' + decision + '"]').click(),
      ]);
      stage = decision + ' POST assertions';
      const posted = await postResponse;
      assert.equal(posted.status(), 303);
      assert.ok(posted.headers()['content-security-policy'].includes(policy));
      stage = decision + ' callback assertions';
      const result = new URL(page.url());
      assert.equal(result.searchParams.get('state'), 'browser-state');
      assert.equal(result.searchParams.get('keep'), '1');
      assert.equal(hits.at(-1).method, 'GET');
      assert.equal(result.searchParams.has('code'), decision === 'allow');
      assert.equal(result.searchParams.get('error'), decision === 'deny' ? 'access_denied' : null);
      stage = decision + ' replay';
      const replay = await context.request.post(config.base + '/wp-admin/admin-post.php', {
        form: { ...fields, decision }, maxRedirects: 0,
      });
      assert.equal(replay.status(), 403);
      assert.equal(replay.headers()['x-etchwp-oauth-reason'], 'consent_unavailable');
      console.log('PASS browser ' + decision + ': external callback and replay rejection');
    }
    stage = 'unregistered callback';
    params.set('redirect_uri', 'https://unregistered.example.test/callback');
    const invalid = await page.goto(config.base + '/wp-admin/admin-post.php?' + params);
    assert.equal(invalid.status(), 400);
    assert.equal(invalid.headers()['location'], undefined);
    assert.equal(hits.length, 2);
    console.log('PASS browser rejects unregistered callback');
  } finally {
    await browser.close();
    await closeCallback();
  }
})().catch(() => {
  // Browser errors can contain callback codes or fixture credentials; keep CI output secret-free.
  console.error('Browser OAuth regression failed at ' + stage + '; inspect locally with disposable fixture data.');
  process.exitCode = 1;
});
