// Real-browser checks against the disposable test app, served by DDEV's own web server.
// `ddev test --task=browser` installs and seeds the app, then waits while these scenarios run.
import assert from 'node:assert/strict';
import { spawn, spawnSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';

import { chromium } from 'playwright';

const root = path.resolve(import.meta.dirname, '../..');
const runtime = path.join(root, '.cache/verbb-tests');
const settingsFile = path.join(runtime, 'app/config/knock-knock.json');
const runId = randomUUID();

// Each scenario's settings go in the config file, the way a project would set them, on top of a protected site
async function configure(settings) {
    await writeConfig({ enabled: true, password: 'browser-password', ...settings });
}

// The config file is a fixed stub that reads these settings as JSON on every request (see tests/runtime/browser.php).
// Rewriting the PHP file itself isn't reliable: opcache only recompiles it when its modification time changes,
// and a write from the host doesn't always change the time PHP-FPM sees inside DDEV. A host write also takes a moment
// to appear inside the container, so wait until it has before the next request.
async function writeConfig(settings) {
    const contents = JSON.stringify(settings);
    const containerPath = `/var/www/html/${path.relative(root, settingsFile)}`;
    const deadline = Date.now() + 20_000;
    fs.writeFileSync(settingsFile, contents);

    while (spawnSync('ddev', ['exec', 'cat', containerPath], { cwd: root, encoding: 'utf8' }).stdout.trim() !== contents) {
        if (Date.now() > deadline) throw new Error('The settings file never reached the container');
        await new Promise(resolve => setTimeout(resolve, 250));
    }
}

async function waitForRuntime(provision) {
    const deadline = Date.now() + 600_000;

    for (;;) {
        if (provision.exitCode !== null) throw new Error(`Browser provisioning exited ${provision.exitCode}`);

        try {
            const metadata = JSON.parse(fs.readFileSync(path.join(runtime, 'browser.json'), 'utf8'));
            if (metadata.runId === runId) return metadata;
        } catch {}

        if (Date.now() > deadline) throw new Error('Browser provisioning timed out');
        await new Promise(resolve => setTimeout(resolve, 250));
    }
}

const scenarios = {
    async 'the prompt lets a visitor in with the right password'({ browser, url }) {
        await configure({});
        const page = await (await browser.newContext({ ignoreHTTPSErrors: true })).newPage();

        await page.goto(`${url}/members/secret`);
        assert.equal(new URL(page.url()).pathname, '/knock-knock/who-is-there');

        await page.locator('input[name="password"]').fill('wrong-password');
        await Promise.all([page.waitForLoadState('load'), page.locator('button[type="submit"]').click()]);
        assert.match(await page.textContent('body'), /That password isn’t right/);

        await page.locator('input[name="password"]').fill('browser-password');
        await Promise.all([page.waitForURL(`${url}/members/secret`), page.locator('button[type="submit"]').click()]);
        assert.match(await page.textContent('body'), /SECRET-MEMBERS-PAGE/);
    },

    async 'a missing image loaded alongside the prompt doesn’t change where the visitor returns to'({ browser, url }) {
        await configure({});
        const page = await (await browser.newContext({ ignoreHTTPSErrors: true })).newPage();

        await page.goto(`${url}/members/secret`);

        // Browsers fetch /favicon.ico like this, and a site without one sends the request on to Craft
        await page.evaluate(() => new Promise(resolve => {
            const image = new Image();
            image.onload = image.onerror = resolve;
            image.src = '/favicon.ico';
        }));

        await page.locator('input[name="password"]').fill('browser-password');
        await Promise.all([page.waitForLoadState('load'), page.locator('button[type="submit"]').click()]);
        assert.equal(new URL(page.url()).pathname, '/members/secret');
    },

    async 'the static caching prompt fetches its token and unlocks the page in place'({ browser, url }) {
        await configure({ enableStaticCaching: true });
        const page = await (await browser.newContext({ ignoreHTTPSErrors: true })).newPage();

        await page.goto(`${url}/members/secret`);
        assert.equal(new URL(page.url()).pathname, '/members/secret');
        await page.waitForSelector('input[name="CRAFT_CSRF_TOKEN"]', { state: 'attached' });

        await page.locator('input[name="password"]').fill('browser-password');
        await Promise.all([page.waitForURL(`${url}/members/secret`), page.locator('button[type="submit"]').click()]);
        await page.waitForLoadState('load');
        assert.match(await page.textContent('body'), /SECRET-MEMBERS-PAGE/);
    },

    async 'the Activity screen shows lockouts and clears them'({ browser, url, admin }) {
        await configure({ checkInvalidLogins: true, maxInvalidLogins: 2 });

        // A visitor locks themselves out. An earlier scenario can have left an attempt, so stop once the form is disabled
        const visitor = await (await browser.newContext({ ignoreHTTPSErrors: true })).newPage();
        const password = visitor.locator('input[name="password"]');
        await visitor.goto(`${url}/members/secret`);

        for (let i = 0; i < 2 && await password.isEnabled(); i++) {
            await password.fill('wrong-password');
            await Promise.all([visitor.waitForEvent('load'), visitor.locator('button[type="submit"]').click()]);
        }

        assert.equal(await password.isDisabled(), true);

        const page = await (await browser.newContext({ ignoreHTTPSErrors: true })).newPage();
        await page.goto(`${url}/admin/login`);
        await page.getByRole('textbox', { name: 'Username or Email' }).fill(admin.username);
        await page.getByRole('textbox', { name: 'Password', exact: true }).fill(admin.password);
        await Promise.all([page.waitForURL(link => !link.pathname.endsWith('/login')), page.getByRole('button', { name: 'Sign in', exact: true }).click()]);

        await page.goto(`${url}/admin/knock-knock/activity`);
        const lockouts = page.locator('[data-kk-lockouts] pk-data-table');
        const attempts = page.locator('[data-kk-attempts] pk-data-table');

        await lockouts.getByRole('cell', { name: '2', exact: true }).waitFor();
        await attempts.getByText('/members/secret').first().waitFor();

        // Searching narrows the attempts to matching paths
        // The search sits in the Failed Attempts heading row, in the table's detached toolbar
        const toolbar = page.locator('pk-data-table-toolbar[for="kk-attempts-table"]');
        const search = toolbar.getByRole('searchbox').or(toolbar.getByRole('textbox')).first();
        await search.fill('no-such-path');
        await attempts.getByText('No attempts match your search.').waitFor();
        await search.fill('');
        await attempts.getByText('/members/secret').first().waitFor();

        await page.getByRole('button', { name: 'Clear activity' }).click();
        await page.locator('pk-dialog[open] pk-button[variant="primary"]', { hasText: 'Clear activity' }).click();

        await lockouts.getByText('No IP addresses are locked out.').waitFor();
        await attempts.getByText('No failed attempts').waitFor();
    },

    async 'the Exceptions settings add the administrator’s IP and save it'({ browser, url, admin }) {
        // No config file, so the settings page can save Allow IPs rather than showing them as overridden
        await writeConfig({});

        const page = await (await browser.newContext({ ignoreHTTPSErrors: true })).newPage();
        await page.goto(`${url}/admin/login`);
        await page.getByRole('textbox', { name: 'Username or Email' }).fill(admin.username);
        await page.getByRole('textbox', { name: 'Password', exact: true }).fill(admin.password);
        await Promise.all([page.waitForURL(link => !link.pathname.endsWith('/login')), page.getByRole('button', { name: 'Sign in', exact: true }).click()]);

        await page.goto(`${url}/admin/knock-knock/settings/exceptions`);
        const ip = await page.locator('[data-kk-add-ip]').getAttribute('data-kk-add-ip');
        const field = page.locator('textarea[name="settings[allowIps]"]');

        await page.getByRole('button', { name: 'Add my IP' }).click();
        assert.match(await field.inputValue(), new RegExp(`^${ip.replace(/[.:]/g, '\\$&')} # `, 'm'));
        assert.equal(await page.getByRole('button', { name: 'Add my IP' }).isDisabled(), true);

        await Promise.all([page.waitForLoadState('load'), page.locator('#main-form button[type="submit"]').first().click()]);
        const notice = [page.url(), ...(await page.locator('ul.errors li, .notification, #notifications').allTextContents())];
        await page.goto(`${url}/admin/knock-knock/settings/exceptions`);
        if (!(await field.inputValue()).includes(ip)) throw new Error(`Not saved. Page said: ${notice.join(' ').replace(/\s+/g, ' ').trim().slice(0, 300)}`);
        assert.match(await field.inputValue(), new RegExp(ip.replace(/[.:]/g, '\\$&')));
    },

    async 'the automation key can be copied without the clipboard API'({ browser, url, admin }) {
        await writeConfig({});

        const page = await (await browser.newContext({ ignoreHTTPSErrors: true })).newPage();
        // Browsers leave the API out over HTTP
        await page.addInitScript(() => Object.defineProperty(Navigator.prototype, 'clipboard', { value: undefined }));
        await signIn(page, url, admin);
        await page.goto(`${url}/admin/knock-knock/settings/exceptions`);
        await page.getByRole('button', { name: 'Generate a key' }).click();
        const field = page.locator('input[name="settings[automationKey]"]');
        const key = await field.inputValue();

        await page.getByRole('button', { name: 'Copy', exact: true }).click();
        await field.fill('');
        await field.press('ControlOrMeta+V');
        assert.equal(await field.inputValue(), key);

        // A key from the config file is read-only, and can still be copied
        await writeConfig({ automationKey: 'key-from-the-config-file' });
        await page.reload();
        assert.equal(await field.isDisabled(), true);
        assert.equal(await page.locator('[data-kk-key-generate]').count(), 0);
        await page.getByRole('button', { name: 'Copy', exact: true }).click();
        assert.equal(await field.isDisabled(), true);
        const allowIps = page.locator('textarea[name="settings[allowIps]"]');
        await allowIps.fill('');
        await allowIps.press('ControlOrMeta+V');
        assert.equal(await allowIps.inputValue(), 'key-from-the-config-file');
    },
};

// Screenshots of the screens each run checks, for reviewing the interface by eye
const screenshots = path.join(runtime, 'screenshots');

async function signIn(page, url, admin) {
    await page.goto(`${url}/admin/login`);
    await page.getByRole('textbox', { name: 'Username or Email' }).fill(admin.username);
    await page.getByRole('textbox', { name: 'Password', exact: true }).fill(admin.password);
    await Promise.all([page.waitForURL(link => !link.pathname.endsWith('/login')), page.getByRole('button', { name: 'Sign in', exact: true }).click()]);
}

async function checkPage(page, name) {
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    assert.ok(overflow <= 1, `${name} scrolls sideways by ${overflow}px`);
    await page.screenshot({ path: path.join(screenshots, `${name}.png`), fullPage: true });
}

scenarios['the control panel screens render without errors'] = async ({ browser, url, admin }) => {
    await writeConfig({});
    fs.mkdirSync(screenshots, { recursive: true });
    const page = await (await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1360, height: 900 } })).newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await signIn(page, url, admin);

    await page.goto(`${url}/admin/knock-knock`);
    await page.locator('.kk-status-table').waitFor();
    await checkPage(page, 'status');

    for (const section of ['protection', 'access', 'exceptions', 'security', 'appearance', 'caching']) {
        const response = await page.goto(`${url}/admin/knock-knock/settings/${section}`);
        assert.equal(response.status(), 200, `${section} settings returned ${response.status()}`);
        await checkPage(page, `settings-${section}`);
    }

    // Choosing "only some URLs" shows the Protected URLs list
    await page.goto(`${url}/admin/knock-knock/settings/protection`);
    assert.equal(await page.locator('[data-kk-scope-only]').isHidden(), true);
    assert.equal(await page.locator('textarea[name="settings[unprotectedUrls]"]').isVisible(), true);
    await page.getByText('Only some URLs', { exact: true }).click();
    assert.equal(await page.locator('[data-kk-scope-only]').isVisible(), true);
    // With no unprotected URLs yet, they fold away under "Except these URLs"
    await page.getByText('Except these URLs (0)').click();
    assert.equal(await page.locator('textarea[name="settings[unprotectedUrls]"]').isVisible(), true);

    // The preview follows unsaved appearance values
    await page.goto(`${url}/admin/knock-knock/settings/appearance`);
    await page.locator('input[name="settings[loginHeading]"]').fill('Harbour staging');
    await page.getByText('Grid', { exact: true }).click();
    const frame = page.frameLocator('[data-kk-preview-frame] iframe');
    await frame.locator('h1', { hasText: 'Harbour staging' }).waitFor({ timeout: 5000 });
    assert.equal(await frame.locator('main.kk-page--grid').count(), 1);
    await checkPage(page, 'settings-appearance-preview');

    // The automation key buttons fill and clear the field, and the IP limit shows only once there's a key
    await page.goto(`${url}/admin/knock-knock/settings/exceptions`);
    assert.equal(await page.locator('textarea[name="settings[automationKeyIps]"]').isHidden(), true);
    await page.getByRole('button', { name: 'Generate a key' }).click();
    assert.match(await page.locator('input[name="settings[automationKey]"]').inputValue(), /^[0-9a-f]{64}$/);
    assert.equal(await page.locator('textarea[name="settings[automationKeyIps]"]').isVisible(), true);
    assert.equal(await page.getByRole('button', { name: 'Generate a key' }).isHidden(), true);
    await page.getByRole('button', { name: 'Remove' }).click();
    assert.equal(await page.locator('input[name="settings[automationKey]"]').inputValue(), '');
    assert.equal(await page.getByRole('button', { name: 'Generate a key' }).isVisible(), true);

    // The access cookie name only matters with static caching on
    await page.goto(`${url}/admin/knock-knock/settings/caching`);
    assert.equal(await page.locator('input[name="settings[staticCacheCookieName]"]').isHidden(), true);
    await page.locator('#settings-enableStaticCaching-field .selectize-input').click();
    await page.locator('.selectize-dropdown:visible [data-value="1"]').click();
    assert.equal(await page.locator('input[name="settings[staticCacheCookieName]"]').isVisible(), true);

    // Remember Access For shows its custom duration only for Custom
    await page.goto(`${url}/admin/knock-knock/settings/access`);
    assert.equal(await page.locator('input[name="settings[cookieDuration]"]').isHidden(), true);
    await page.locator('select[name="settings[cookieDurationPreset]"]').selectOption('custom');
    assert.equal(await page.locator('input[name="settings[cookieDuration]"]').isVisible(), true);

    await page.goto(`${url}/admin/knock-knock/activity`);
    await page.locator('[data-kk-lockouts] pk-data-table').waitFor();
    await checkPage(page, 'activity');

    assert.deepEqual(errors, []);
};

scenarios['the login page uses the appearance settings'] = async ({ browser, url }) => {
    // An earlier scenario saves this browser's IP to Allow IPs, which would let the visitor straight in
    await configure({ allowIps: [], protectedUrls: ['members/(.*)'], loginHeading: 'Harbour staging', loginMessage: 'Ask your project manager for the password.', loginBackgroundPattern: 'grid', loginButtonColor: '#0f8a5f' });
    fs.mkdirSync(screenshots, { recursive: true });

    for (const [name, viewport] of [['desktop', { width: 1280, height: 800 }], ['phone', { width: 390, height: 844 }]]) {
        const page = await (await browser.newContext({ ignoreHTTPSErrors: true, viewport })).newPage();
        const response = await page.goto(`${url}/members/secret`);
        if (!(await page.locator('h1').count())) {
            throw new Error(`No heading at ${page.url()} (${response?.status()}): ${(await page.textContent('body')).replace(/\s+/g, ' ').slice(0, 300)}`);
        }
        assert.equal(await page.locator('h1').textContent(), 'Harbour staging');
        assert.equal(await page.getByLabel('Password', { exact: true }).count(), 1);
        // Craft's own primary button colour mustn't win over Button Color
        assert.equal(await page.locator('button[type="submit"]').evaluate(button => getComputedStyle(button).backgroundColor), 'rgb(15, 138, 95)');
        await checkPage(page, `login-${name}`);

        await page.locator('input[name="password"]').fill('wrong-password');
        await Promise.all([page.waitForLoadState('load'), page.locator('button[type="submit"]').click()]);
        assert.match(await page.textContent('body'), /That password isn’t right/);
        await checkPage(page, `login-${name}-wrong`);
    }
};

scenarios['the control panel asks for the password in place, then returns to the page asked for'] = async ({ browser, url, admin }) => {
    // An earlier scenario saves this browser's IP to Allow IPs, which would let the visitor straight in
    await configure({ allowIps: [], cpProtectionMode: 'password' });
    fs.mkdirSync(screenshots, { recursive: true });
    const page = await (await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1280, height: 800 } })).newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));

    // The prompt shows at the control panel page itself, before Craft's own login
    await page.goto(`${url}/admin/knock-knock/activity`);
    assert.equal(new URL(page.url()).pathname, '/admin/knock-knock/activity');
    assert.equal((await page.locator('h1').textContent()).trim(), 'Control panel locked');
    assert.equal(await page.getByRole('textbox', { name: 'Username or Email' }).count(), 0);
    await checkPage(page, 'control-panel-prompt');

    await page.getByLabel('Password', { exact: true }).fill('wrong-password');
    await page.getByRole('button', { name: 'Unlock' }).click();
    await page.getByText('That password isn’t right').waitFor();
    assert.equal(await page.getByRole('textbox', { name: 'Username or Email' }).count(), 0);

    // With the password, Craft takes over and asks a guest to sign in, then returns them to the page they asked for
    await page.getByLabel('Password', { exact: true }).fill('browser-password');
    await Promise.all([page.waitForURL(link => link.pathname === '/admin/login'), page.getByRole('button', { name: 'Unlock' }).click()]);
    await page.getByRole('textbox', { name: 'Username or Email' }).fill(admin.username);
    await page.getByRole('textbox', { name: 'Password', exact: true }).fill(admin.password);
    await Promise.all([page.waitForURL(link => link.pathname === '/admin/knock-knock/activity'), page.getByRole('button', { name: 'Sign in', exact: true }).click()]);

    // Craft's login page itself is covered too, whichever way a new visitor reaches it
    const visitor = await (await browser.newContext({ ignoreHTTPSErrors: true })).newPage();
    await visitor.goto(`${url}/admin/login`);
    assert.equal((await visitor.locator('h1').textContent()).trim(), 'Control panel locked');
    assert.equal(await visitor.getByRole('textbox', { name: 'Username or Email' }).count(), 0);

    assert.deepEqual(errors, []);
};

const provision = spawn('ddev', ['test', '--task=browser', `--browser-run=${runId}`], { cwd: root, stdio: 'inherit' });
const provisionDone = new Promise(resolve => provision.on('exit', code => resolve(code ?? 1)));
let failures = 0;

try {
    const metadata = await waitForRuntime(provision);
    const browser = await chromium.launch();

    try {
        // KK_SCENARIO runs only the scenarios whose names contain it
        const only = process.env.KK_SCENARIO;

        for (const [name, scenario] of Object.entries(scenarios).filter(([name]) => !only || name.includes(only))) {
            try {
                await scenario({ browser, url: metadata.url, admin: metadata.admin });
                console.log(`✓ ${name}`);
            } catch (error) {
                failures++;
                console.error(`✗ ${name}\n${error.message ?? error}`);
            }
        }
    } finally {
        await browser.close();
    }
} finally {
    fs.mkdirSync(runtime, { recursive: true });
    fs.writeFileSync(path.join(runtime, `browser-done-${runId}`), 'finished');
}

const provisionExit = await provisionDone;
console.log(failures ? `${failures} browser scenario(s) failed.` : 'All browser scenarios passed.');
process.exit(failures || provisionExit ? 1 : 0);
