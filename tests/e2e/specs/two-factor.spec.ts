import { execFileSync } from 'node:child_process';
import { createHmac } from 'node:crypto';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test, expect, type Page } from '@playwright/test';

/**
 * Two-factor authentication, end to end: turn 2FA on from the profile page
 * with a real TOTP code, prove the next login is challenged and accepts a
 * recovery code, then turn 2FA off again.
 *
 * Runs on its own seeded account (scripts/e2e/fixtures/E2EAdminSeeder.php),
 * not the smoke spec's admin. Every attempt re-runs that seeder first, so a
 * CI retry after a failure with 2FA still on starts from 2FA off again.
 *
 * The second login uses a recovery code rather than a fresh TOTP: Fortify
 * rejects a code it has already accepted, and activation just used the
 * current one.
 */
const EMAIL = 'e2e-2fa@example.test';
const PASSWORD = process.env.E2E_ADMIN_PASSWORD ?? 'e2e-test-password-only';
// Same default as scripts/bootstrap-fixture-app.sh; CI exports E2E_FIXTURE_DIR.
const FIXTURE_DIR = process.env.E2E_FIXTURE_DIR ?? join(tmpdir(), 'sk-e2e-fixture');

/** RFC 6238 TOTP with the defaults Fortify's Google2FA engine uses: SHA-1, 6 digits, 30 s step. */
function totp(base32Secret: string, offsetSteps = 0): string {
    const bits = [...base32Secret]
        .map((char) => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'.indexOf(char).toString(2).padStart(5, '0'))
        .join('');
    const key = Buffer.from(bits.match(/.{8}/g)!.map((byte) => parseInt(byte, 2)));
    const counter = Buffer.alloc(8);
    counter.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30_000) + offsetSteps));
    const hmac = createHmac('sha1', key).update(counter).digest();
    const offset = hmac[hmac.length - 1] & 0xf;

    return String((hmac.readUInt32BE(offset) & 0x7fffffff) % 1_000_000).padStart(6, '0');
}

async function logIn(page: Page) {
    await page.goto('/login');
    await page.getByLabel('Email Address').fill(EMAIL);
    await page.getByLabel('Password', { exact: true }).fill(PASSWORD);
    await page.getByRole('button', { name: 'Sign In', exact: true }).click();

    await expect(page).not.toHaveURL(/\/login/);
}

async function openTwoFactorTab(page: Page) {
    await page.goto('/profile');
    // The upgrade fixture keeps the old profile page, where the tab is named after 2FA alone.
    await page.getByRole('tab', { name: /^(Sign-in security|Two-Factor Authentication)/ }).click();
}

// Every 2FA change on the profile page asks for the password first.
async function confirmPassword(page: Page) {
    const dialog = page.getByRole('dialog', { name: 'Confirm Password' });
    await dialog.getByLabel('Password', { exact: true }).fill(PASSWORD);
    await dialog.getByRole('button', { name: 'Confirm' }).click();

    await expect(dialog).toBeHidden();
}

test.beforeEach(() => {
    execFileSync('php', ['artisan', 'db:seed', '--class=Database\\Seeders\\E2EAdminSeeder', '--force', '--no-interaction'], {
        cwd: FIXTURE_DIR,
        stdio: 'inherit',
    });
});

test('enable 2FA, pass the login challenge with a recovery code, disable 2FA', async ({ page }) => {
    // Two full logins, two password confirms and a TOTP round trip: the 30 s default is too tight on CI runners.
    test.setTimeout(90_000);
    let recoveryCode = '';

    await test.step('enable 2FA with a TOTP code and keep one recovery code', async () => {
        await logIn(page);
        await openTwoFactorTab(page);
        await page.getByRole('button', { name: 'Enable', exact: true }).click();
        await confirmPassword(page);

        // The manual-entry setup key is the only base32 <code> on the page.
        const setupKey = page.locator('code').filter({ hasText: /[A-Z2-7]{16}/ });
        await expect(setupKey).toBeVisible();
        const secret = (await setupKey.textContent())!.replace(/\s/g, '');

        // InputOtp renders one textbox per digit. Typing relies on its focus
        // hopping box to box, which drops or misplaces digits; fill each box.
        const verify = page.getByRole('button', { name: 'Verify & Activate' });
        const form = page.locator('form').filter({ has: verify });
        const digits = form.getByRole('textbox');
        async function enterCode(code: string) {
            for (const [index, digit] of [...code].entries()) {
                await digits.nth(index).fill(digit);
            }
            for (const [index, digit] of [...code].entries()) {
                await expect(digits.nth(index)).toHaveValue(digit);
            }
        }

        const nearbyCodes = [-2, -1, 0, 1, 2].map((step) => totp(secret, step));
        const invalidCode = ['111111', '222222', '333333', '444444', '555555', '666666'].find(
            (candidate) => !nearbyCodes.includes(candidate),
        )!;
        await enterCode(invalidCode);
        await verify.click();
        await expect(form.getByText('The provided two factor authentication code was invalid.')).toBeVisible();

        await enterCode(totp(secret));
        await verify.click();

        await expect(page.getByText('Two-factor authentication is on')).toBeVisible();

        // Fortify recovery codes are two 10-character halves joined by a dash.
        const recovery = page.locator('code').filter({ hasText: /[A-Za-z0-9]{10}-[A-Za-z0-9]{10}/ }).first();
        await expect(recovery).toBeVisible();
        recoveryCode = (await recovery.textContent())!.trim();
    });

    await test.step('a fresh login is challenged and accepts the recovery code', async () => {
        // Leave the page first: its last reload may still be in flight, and the
        // answer would set the session cookie again after the clear.
        await page.goto('about:blank');
        await page.context().clearCookies();
        await logIn(page);
        await expect(page).toHaveURL(/\/two-factor-challenge/);

        await page.getByRole('link', { name: 'Use a recovery code' }).click();
        await page.getByLabel('Recovery Code').fill(recoveryCode);
        await page.getByRole('button', { name: 'Verify', exact: true }).click();

        await expect(page).not.toHaveURL(/\/(two-factor-challenge|login)/);
    });

    await test.step('disable 2FA again', async () => {
        await openTwoFactorTab(page);
        await page.getByRole('button', { name: 'Disable', exact: true }).click();
        await confirmPassword(page);

        await expect(page.getByRole('button', { name: 'Enable', exact: true })).toBeVisible();
    });
});
