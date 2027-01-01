// API tests for emailed codes: verifying the email at sign-up (AUTH-06) and forgotten passwords (AUTH-05).
// No real email is sent: the server writes each one to a file, and the tests read the code from there.
const { test, describe, before, after } = require('node:test');
const assert = require('node:assert');
const http = require('node:http');
const { resetDatabase, adminQuery, startPhpServer, appClient, emailsTo, codeFor, randomIp, signUp } = require('./setup');

let server;
let baseUrl;

async function call(method, path, { token, body, cookie, ip = randomIp(), base = baseUrl } = {}) {
  const res = await fetch(base + path, {
    method,
    headers: { 'Content-Type': 'application/json', 'X-Test-IP': ip,
      ...(token ? { Authorization: `Bearer ${token}` } : {}), ...(cookie ? { Cookie: cookie } : {}) },
    body: body === undefined ? undefined : JSON.stringify(body),
  });
  const text = await res.text();
  return { status: res.status, body: text ? JSON.parse(text) : null, cookie: (res.headers.get('set-cookie') || '').split(';')[0] };
}
const post = (route, body, options) => call('POST', `/api/auth/${route}`, { body, ...options });
const register = (email, options) => post('register', { full_name: 'Test', email, password: 'secret123' }, options);
const newUser = (email) => signUp(baseUrl, { full_name: 'Test', email, password: 'secret123' });
/** A code that is certainly not the right one. */
const wrongCode = (code) => String((Number(code) + 1) % 1000000).padStart(6, '0');
/** Pretends the minutes have passed, for the waiting times and the expiry. */
const minutesPass = (email, n) => adminQuery(`UPDATE email_codes SET created_at = created_at - $2 * INTERVAL '1 minute',
  expires_at = expires_at - $2 * INTERVAL '1 minute' WHERE email = $1`, [email, n]);

before(async () => {
  await resetDatabase();
  server = await startPhpServer();
  baseUrl = server.baseUrl;
});

after(() => {
  if (server) server.stop();
});

describe('verify email at sign-up (AUTH-06)', () => {
  test('a new user is not logged in until the emailed code is entered', async () => {
    const email = 'new@test.pk';
    const reg = await register(email);
    assert.strictEqual(reg.status, 201);
    assert.deepStrictEqual(reg.body, { needs_verification: true, email, code_sent: true });
    assert.strictEqual(reg.cookie, '', 'no website session yet');

    const login = await post('login', { email, password: 'secret123' });
    assert.strictEqual(login.status, 403);
    assert.strictEqual(login.body.needs_verification, true);
    assert.strictEqual(login.body.token, undefined);
    assert.strictEqual(login.cookie, '');
    assert.strictEqual(emailsTo(email).length, 1, 'the first code still works, so no second email');

    const ok = await post('verify-email', { email, code: codeFor(email) });
    assert.strictEqual(ok.status, 200);
    assert.strictEqual((await call('GET', '/api/accounts', { token: ok.body.token })).status, 200);
    assert.strictEqual((await call('GET', '/api/accounts', { cookie: ok.cookie })).status, 200);
    assert.strictEqual((await post('login', { email, password: 'secret123' })).status, 200);

    const again = await post('verify-email', { email, code: codeFor(email) });
    assert.strictEqual(again.status, 400);
    assert.match(again.body.error, /already been used/);
  });

  test('a wrong password says nothing about verification', async () => {
    await register('quiet@test.pk');
    const r = await post('login', { email: 'quiet@test.pk', password: 'nope' });
    assert.deepStrictEqual([r.status, r.body], [401, { error: 'Wrong email or password.' }]);
  });

  test('send a new code: after a minute, and only the newest code works', async () => {
    const email = 'again@test.pk';
    await register(email);
    const first = codeFor(email);
    assert.strictEqual((await post('resend-code', { email })).status, 429);
    await minutesPass(email, 2);
    assert.strictEqual((await post('resend-code', { email })).status, 200);
    assert.strictEqual(emailsTo(email).length, 2);
    if (first !== codeFor(email)) {
      assert.strictEqual((await post('verify-email', { email, code: first })).status, 400);
    }
    assert.strictEqual((await post('verify-email', { email, code: codeFor(email) })).status, 200);
  });

  test('logging in after the code expired emails a new one', async () => {
    const email = 'late@test.pk';
    await register(email);
    await minutesPass(email, 11);
    assert.match((await post('verify-email', { email, code: codeFor(email) })).body.error, /expired/);
    assert.strictEqual((await post('login', { email, password: 'secret123' })).status, 403);
    assert.strictEqual(emailsTo(email).length, 2);
    assert.strictEqual((await post('verify-email', { email, code: codeFor(email) })).status, 200);
  });

  test('sign-up refuses an address that is not an email', async () => {
    assert.strictEqual((await register('a b@test.pk')).status, 400);
  });
});

describe('forgot password (AUTH-05)', () => {
  test('the code sets a new password and ends every older log-in', async () => {
    const email = 'forgot@test.pk';
    const { token } = await newUser(email);
    const { cookie } = await post('login', { email, password: 'secret123' });
    await minutesPass(email, 2);
    assert.strictEqual((await post('forgot-password', { email: 'FORGOT@test.pk' })).status, 200);
    const code = codeFor(email);

    const short = await post('reset-password', { email, code, password: '123' });
    assert.strictEqual(short.status, 400, 'a short password does not use up the code');
    assert.strictEqual((await post('reset-password', { email, code, password: 'brand-new-1' })).status, 200);

    assert.strictEqual((await call('GET', '/api/accounts', { token })).status, 401, 'the old app token');
    assert.strictEqual((await call('GET', '/api/accounts', { cookie })).status, 401, 'the old website session');
    assert.strictEqual((await post('login', { email, password: 'secret123' })).status, 401);
    const login = await post('login', { email, password: 'brand-new-1' });
    assert.strictEqual(login.status, 200);
    assert.strictEqual((await call('GET', '/api/accounts', { token: login.body.token })).status, 200);

    const reused = await post('reset-password', { email, code, password: 'another-one' });
    assert.match(reused.body.error, /already been used/);
  });

  test('five wrong tries stop the code, even for the right one', async () => {
    const email = 'guess@test.pk';
    await newUser(email);
    await minutesPass(email, 2);
    await post('forgot-password', { email });
    const code = codeFor(email);
    const attempt = (c) => post('reset-password', { email, code: c, password: 'brand-new-1' });
    for (let i = 1; i <= 4; i++) assert.match((await attempt(wrongCode(code))).body.error, /isn’t right/);
    assert.match((await attempt(wrongCode(code))).body.error, /Too many wrong tries/);
    assert.match((await attempt(code)).body.error, /Too many wrong tries/);
    assert.strictEqual((await post('login', { email, password: 'secret123' })).status, 200, 'the password did not change');
  });

  test('an expired code and a sign-up code are refused', async () => {
    const email = 'old@test.pk';
    await newUser(email);
    await minutesPass(email, 2);
    await post('forgot-password', { email });
    await minutesPass(email, 11);
    assert.match((await post('reset-password', { email, code: codeFor(email), password: 'brand-new-1' })).body.error, /expired/);

    await register('mixed@test.pk');
    const r = await post('reset-password', { email: 'mixed@test.pk', code: codeFor('mixed@test.pk'), password: 'brand-new-1' });
    assert.match(r.body.error, /no code/);
  });

  test('the answers are the same for an email without an account', async () => {
    await newUser('known@test.pk');
    await minutesPass('known@test.pk', 2);
    const answers = [];
    for (const email of ['known@test.pk', 'unknown@test.pk']) {
      const steps = [await post('forgot-password', { email }), await post('forgot-password', { email })];
      const wrong = email.startsWith('known') ? wrongCode(codeFor(email)) : '123456';
      for (let i = 0; i < 6; i++) steps.push(await post('reset-password', { email, code: wrong, password: 'brand-new-1' }));
      answers.push(steps.map((s) => [s.status, s.body.error?.replace(/\d+/, 'N') ?? s.body.message]));
    }
    assert.deepStrictEqual(answers[0], answers[1]);
    assert.strictEqual(emailsTo('unknown@test.pk').length, 0);
  });

  test('a reset also verifies the email and clears the wrong-password wait', async () => {
    const email = 'locked@test.pk';
    await register(email);
    await minutesPass(email, 2);
    const ip = randomIp();
    for (let i = 0; i < 5; i++) await post('login', { email, password: 'wrong' }, { ip });
    assert.strictEqual((await post('login', { email, password: 'secret123' }, { ip })).status, 429);
    await post('forgot-password', { email }, { ip });
    await post('reset-password', { email, code: codeFor(email), password: 'brand-new-1' }, { ip });
    assert.strictEqual((await post('login', { email, password: 'brand-new-1' }, { ip })).status, 200);
  });
});

describe('limits and storage', () => {
  test('at most 5 codes an hour per email', async () => {
    const email = 'five@test.pk';
    for (let i = 1; i <= 5; i++) {
      assert.strictEqual((await post('forgot-password', { email })).status, 200, `code ${i}`);
      await minutesPass(email, 2);
    }
    const sixth = await post('forgot-password', { email });
    assert.strictEqual(sixth.status, 429);
    assert.match(sixth.body.error, /in 50 minutes/);
  });

  test('at most 20 codes an hour per IP address, also when asked for at the same moment', async () => {
    const ip = randomIp();
    for (let i = 1; i <= 18; i++) await post('forgot-password', { email: `many${i}@test.pk` }, { ip });
    // room for 2 more: 6 database connections ask together
    const clients = await Promise.all(Array.from({ length: 6 }, () => appClient()));
    try {
      const waits = await Promise.all(clients.map(async (c, i) => (await c.query(
        "SELECT create_email_code($1, 'reset_password', REPEAT('a', 64), $2) AS wait", [`together${i}@test.pk`, ip])).rows[0].wait));
      assert.strictEqual(waits.filter((w) => w === 0).length, 2);
    }
    finally { await Promise.all(clients.map((c) => c.end())); }
    assert.strictEqual((await post('forgot-password', { email: 'many99@test.pk' }, { ip })).status, 429);
  });

  test('the code itself is not in the database', async () => {
    await register('hash@test.pk');
    const { rows } = await adminQuery("SELECT * FROM email_codes WHERE email = 'hash@test.pk'");
    assert.match(rows[0].code_hash, /^[0-9a-f]{64}$/);
    const values = Object.entries(rows[0]).filter(([k]) => k !== 'code_hash').map(([, v]) => String(v));
    assert.ok(!values.includes(codeFor('hash@test.pk')));
  });
});

describe('the email service', () => {
  test('without settings, sign-up and reset are refused and no account is made', async () => {
    const bare = await startPhpServer({ MAIL_LOG_FILE: '', BREVO_API_KEY: '', MAIL_FROM: '' });
    try {
      assert.strictEqual((await register('nomail@test.pk', { base: bare.baseUrl })).status, 503);
      assert.strictEqual((await post('forgot-password', { email: 'nomail@test.pk' }, { base: bare.baseUrl })).status, 503);
      assert.strictEqual((await adminQuery("SELECT 1 FROM users WHERE email = 'nomail@test.pk'")).rowCount, 0);
    }
    finally { bare.stop(); }
  });

  test('with a key, the code goes to Brevo’s API; a refusal is reported at sign-up', async () => {
    const requests = [];
    let answer = 201;
    const brevo = http.createServer((req, res) => {
      let data = '';
      req.on('data', (chunk) => { data += chunk; });
      req.on('end', () => { requests.push({ key: req.headers['api-key'], body: JSON.parse(data) }); res.writeHead(answer).end('{}'); });
    });
    await new Promise((resolve) => { brevo.listen(0, '127.0.0.1', resolve); });
    const php = await startPhpServer({ MAIL_LOG_FILE: '', BREVO_API_KEY: 'test-key', MAIL_FROM: 'from@test.pk',
      BREVO_API_URL: `http://127.0.0.1:${brevo.address().port}/`, no_proxy: '127.0.0.1' });
    try {
      assert.strictEqual((await register('brevo1@test.pk', { base: php.baseUrl })).body.code_sent, true);
      assert.strictEqual(requests[0].key, 'test-key');
      assert.strictEqual(requests[0].body.sender.email, 'from@test.pk');
      assert.deepStrictEqual(requests[0].body.to, [{ email: 'brevo1@test.pk' }]);
      assert.match(requests[0].body.textContent, /^\d{6}$/m);
      assert.match(requests[0].body.htmlContent, /\d{6}/);
      answer = 401;
      const refused = await register('brevo2@test.pk', { base: php.baseUrl });
      assert.deepStrictEqual([refused.status, refused.body.code_sent], [201, false]);
    }
    finally { php.stop(); brevo.close(); }
  });
});
