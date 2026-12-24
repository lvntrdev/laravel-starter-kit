import { test, expect, type Page } from '@playwright/test';

/**
 * Social sign-in up to the provider's door: both starts (login page, profile
 * page) leave for Google with a complete OAuth request, and a callback with a
 * wrong state is refused. The way back from Google needs real keys, so it is
 * covered by tests/Feature/SocialLogin instead.
 *
 * Google is switched on with dummy keys by scripts/e2e/fixtures/E2EAdminSeeder.php,
 * and the fixture is served outside "local" so the kit sends its CSP: a start the
 * policy blocks (a form post, for one: `form-action 'self'`) fails here.
 */
const EMAIL = process.env.E2E_ADMIN_EMAIL ?? 'e2e-admin@example.test';
const PASSWORD = process.env.E2E_ADMIN_PASSWORD ?? 'e2e-test-password-only';
const STAND_IN = 'Google stand-in';

// The upgrade fixture has no laravel/socialite and keeps its own profile page.
test.skip(!!process.env.SK_UPGRADE_FROM, 'Social login needs the socialite module, which the upgrade fixture lacks.');

// If the stand-in below ever misses, the browser gets an error page, never the real Google.
test.use({ launchOptions: { args: ['--host-resolver-rules=MAP accounts.google.com 127.0.0.1:9'] } });

/**
 * Answers for accounts.google.com. Through CDP because page.route() does not see
 * a request that comes from a redirect, and the login page gets there by one.
 */
async function standInForGoogle(page: Page) {
    const cdp = await page.context().newCDPSession(page);
    cdp.on('Fetch.requestPaused', ({ requestId }) =>
        cdp.send('Fetch.fulfillRequest', {
            requestId,
            responseCode: 200,
            responseHeaders: [{ name: 'Content-Type', value: 'text/html' }],
            body: Buffer.from(`<h1>${STAND_IN}</h1>`).toString('base64'),
        }),
    );
    await cdp.send('Fetch.enable', { patterns: [{ urlPattern: 'https://accounts.google.com/*' }] });
}

async function expectAtGoogle(page: Page, baseURL: string) {
    await expect(page.getByRole('heading', { name: STAND_IN })).toBeVisible();

    const url = new URL(page.url());
    expect(url.origin).toBe('https://accounts.google.com');
    expect(Object.fromEntries(url.searchParams)).toMatchObject({
        client_id: 'e2e-dummy-client-id',
        redirect_uri: new URL('/auth/google/callback', baseURL).href,
        response_type: 'code',
        state: expect.stringMatching(/^\w{40}$/),
        // A SHA-256 hash in unpadded base64url.
        code_challenge: expect.stringMatching(/^[\w-]{43}$/),
        code_challenge_method: 'S256',
    });
}

test.beforeEach(({ page }) => standInForGoogle(page));

test('"Continue with Google" on the login page leaves for Google', async ({ page, baseURL }) => {
    const response = await page.goto('/login');
    // Without the header, reaching Google below would say nothing about the policy.
    expect(response!.headers()['content-security-policy']).toContain("form-action 'self'");

    await page.getByRole('link', { name: 'Continue with Google' }).click();

    await expectAtGoogle(page, baseURL!);
});

test('linking Google from the profile asks for the password, then leaves for Google', async ({ page, baseURL }) => {
    await page.goto('/login');
    await page.getByLabel('Email Address').fill(EMAIL);
    await page.getByLabel('Password', { exact: true }).fill(PASSWORD);
    await page.getByRole('button', { name: 'Sign In', exact: true }).click();
    await expect(page).not.toHaveURL(/\/login/);

    const response = await page.goto('/profile');
    expect(response!.headers()['content-security-policy']).toContain("form-action 'self'");

    await page.getByRole('tab', { name: 'Linked accounts' }).click();
    await page.getByRole('button', { name: 'Link Google' }).click();

    const dialog = page.getByRole('dialog', { name: 'Confirm Password' });
    await dialog.getByLabel('Password', { exact: true }).fill(PASSWORD);
    await expect(page).toHaveURL(/\/profile/);
    await dialog.getByRole('button', { name: 'Confirm' }).click();

    await expectAtGoogle(page, baseURL!);
});

test('a callback with a wrong state returns to the login page with a message', async ({ page, baseURL }) => {
    // A real start first, so the session holds a state to compare with.
    await page.goto('/login');
    await page.getByRole('link', { name: 'Continue with Google' }).click();
    await expectAtGoogle(page, baseURL!);

    await page.goto('/auth/google/callback?code=e2e-code&state=not-the-state-of-this-session');

    await expect(page).toHaveURL(/\/login$/);
    await expect(page.getByText('Could not connect to Google. Please try again.')).toBeVisible();

    await page.goto('/profile');
    await expect(page).toHaveURL(/\/login$/);
});
