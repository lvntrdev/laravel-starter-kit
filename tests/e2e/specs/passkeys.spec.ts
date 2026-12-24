import { execFileSync } from 'node:child_process';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test, expect, type Page } from '@playwright/test';

/**
 * Passkeys, end to end: add one from the profile page, sign in with it, delete
 * it, then prove the server refuses the same passkey. The browser side is
 * Chromium's virtual authenticator, so the signatures are real.
 *
 * Runs on its own seeded account (scripts/e2e/fixtures/E2EAdminSeeder.php).
 * Every attempt re-runs that seeder first, which removes the passkeys a failed
 * attempt left behind.
 *
 * Needs a host name: browsers refuse an IP address as a passkey domain.
 */
const EMAIL = 'e2e-passkey@example.test';
const PASSWORD = process.env.E2E_ADMIN_PASSWORD ?? 'e2e-test-password-only';
// Same default as scripts/bootstrap-fixture-app.sh; CI exports E2E_FIXTURE_DIR.
const FIXTURE_DIR = process.env.E2E_FIXTURE_DIR ?? join(tmpdir(), 'sk-e2e-fixture');
const PASSKEY = 'E2E security key';

/** The authenticator belongs to this page: a second page or context would not see its passkeys. */
async function addVirtualAuthenticator(page: Page) {
    const cdp = await page.context().newCDPSession(page);
    await cdp.send('WebAuthn.enable');
    const { authenticatorId } = await cdp.send('WebAuthn.addVirtualAuthenticator', {
        options: {
            protocol: 'ctap2',
            transport: 'internal',
            hasResidentKey: true,
            hasUserVerification: true,
            isUserVerified: true,
        },
    });

    return async () => (await cdp.send('WebAuthn.getCredentials', { authenticatorId })).credentials;
}

async function openPasskeys(page: Page) {
    await page.goto('/profile');
    // The tab keeps this name while two-factor is on too.
    await page.getByRole('tab', { name: 'Sign-in security' }).click();
}

async function confirmPassword(page: Page) {
    const dialog = page.getByRole('dialog', { name: 'Confirm Password' });
    await dialog.getByLabel('Password', { exact: true }).fill(PASSWORD);
    await dialog.getByRole('button', { name: 'Confirm' }).click();

    await expect(dialog).toBeHidden();
}

async function signOut(page: Page) {
    await page.getByRole('button', { name: 'E2E Passkey' }).click();
    await page.getByRole('menuitem', { name: 'Logout' }).click();

    await expect(page).toHaveURL(/\/login/);
}

/** Presses the passkey button and returns the server's answer to the signed assertion. */
async function signInWithPasskey(page: Page) {
    const answer = page.waitForResponse(
        (response) => new URL(response.url()).pathname === '/passkeys/login' && response.request().method() === 'POST',
    );
    await page.getByRole('button', { name: 'Sign in with a passkey' }).click();

    return answer;
}

// The upgrade fixture customizes app/Models/User.php and Profile/Index.vue, so
// sk:update leaves both without passkey support and the feature stays off.
test.skip(!!process.env.SK_UPGRADE_FROM, 'An app with its own User model has no passkeys until it adds the contract.');

test.beforeEach(() => {
    execFileSync('php', ['artisan', 'db:seed', '--class=Database\\Seeders\\E2EAdminSeeder', '--force', '--no-interaction'], {
        cwd: FIXTURE_DIR,
        stdio: 'inherit',
    });
});

test('add a passkey, sign in with it, delete it, then it is refused', async ({ page }) => {
    // Three logins and two password confirms: the 30 s default is too tight on CI runners.
    test.setTimeout(90_000);
    const storedPasskeys = await addVirtualAuthenticator(page);
    const item = page.getByRole('listitem', { name: PASSKEY });

    await test.step('sign in with the password and add a passkey', async () => {
        await page.goto('/login');
        await page.getByLabel('Email Address').fill(EMAIL);
        await page.getByLabel('Password', { exact: true }).fill(PASSWORD);
        await page.getByRole('button', { name: 'Sign In', exact: true }).click();
        await expect(page).not.toHaveURL(/\/login/);

        await openPasskeys(page);
        await page.getByLabel('Passkey name').fill(PASSKEY);
        const added = page.waitForRequest(
            (request) => new URL(request.url()).pathname === '/user/passkeys' && request.method() === 'POST',
        );
        await page.getByRole('button', { name: 'Add passkey' }).click();
        await confirmPassword(page);

        // The login above was an Inertia visit, so the page's own CSRF meta tag is out of date.
        const headers = (await added).headers();
        expect(headers['x-csrf-token']).toBeUndefined();
        expect(headers['x-xsrf-token']).toBeTruthy();

        await expect(page.getByText('Passkey added.')).toBeVisible();
        await expect(item).toContainText('Never used');
        expect(await storedPasskeys()).toHaveLength(1);
    });

    await test.step('sign in with the passkey alone', async () => {
        await signOut(page);
        const answer = await signInWithPasskey(page);
        expect(answer.status()).toBe(200);
        await expect(page).not.toHaveURL(/\/login/);

        // Same account, and the server recorded the use.
        await expect(page.getByRole('button', { name: 'E2E Passkey' })).toBeVisible();
        await openPasskeys(page);
        await expect(item).toContainText('Last used');
    });

    const pressDelete = async () => {
        await item.getByRole('button', { name: `Delete passkey ${PASSKEY}` }).click();
        await page.getByRole('alertdialog').getByRole('button', { name: 'Delete' }).click();
    };

    await test.step('a 404 on delete is not reported as deleted', async () => {
        // What the server answers once the feature is switched off while this page is open.
        await page.route('**/user/passkeys/*', (route) => route.fulfill({ status: 404, json: {} }), { times: 1 });
        await pressDelete();
        // A passkey sign-in does not count as a password confirmation.
        await confirmPassword(page);

        await expect(page.getByText('Something went wrong. Please try again.')).toBeVisible();
        await expect(page.getByText('Passkey deleted.')).toBeHidden();
        await expect(item).toBeVisible();
    });

    await test.step('delete the passkey', async () => {
        await pressDelete();

        await expect(page.getByText('Passkey deleted.')).toBeVisible();
        await expect(item).toBeHidden();
    });

    await test.step('the deleted passkey is refused', async () => {
        await signOut(page);
        // The device still holds it, so the refusal below is the server's.
        expect(await storedPasskeys()).toHaveLength(1);

        const answer = await signInWithPasskey(page);
        expect(answer.status()).toBe(422);
        await expect(page.getByText('Passkey sign-in failed. Try again or use your password.')).toBeVisible();

        await page.goto('/profile');
        await expect(page).toHaveURL(/\/login/);
    });
});
