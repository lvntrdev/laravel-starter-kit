import { execFileSync } from 'node:child_process';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { expect, test, type Page } from '@playwright/test';

const EMAIL = process.env.E2E_ADMIN_EMAIL ?? 'e2e-admin@example.test';
const PASSWORD = process.env.E2E_ADMIN_PASSWORD ?? 'e2e-test-password-only';
const FIXTURE_DIR = process.env.E2E_FIXTURE_DIR ?? join(tmpdir(), 'sk-e2e-fixture');

async function logIn(page: Page, email = EMAIL) {
    await page.goto('/login');
    await page.getByLabel('Email Address').fill(email);
    await page.getByLabel('Password', { exact: true }).fill(PASSWORD);
    await page.getByRole('button', { name: 'Sign In', exact: true }).click();
    await expect(page).not.toHaveURL(/\/login/);
}

test('password validation errors appear below the corresponding profile fields', async ({ page }) => {
    await logIn(page);
    await page.goto('/profile');
    const tab = page.getByRole('tab', { name: /^Password/ });
    await tab.click();
    const form = page.getByRole('tabpanel').locator('form.sk-fb');

    const scenarios = [
        { current: PASSWORD, password: 'Ab12!z', confirmation: 'Ab12!z', field: 'password', message: /at least \d+ characters/i },
        { current: 'incorrect-fixture-input', password: 'Valid-Example-2027!', confirmation: 'Valid-Example-2027!', field: 'current_password', message: /does not match your current password/i },
        { current: PASSWORD, password: 'Valid-Example-2027!', confirmation: 'Other-Example-2027!', field: 'password_confirmation', message: /must match/i },
    ];

    for (const { current, password, confirmation, field, message } of scenarios) {
        await form.locator('input#current_password').fill(current);
        await form.locator('input[id="password"], input[id="password__control"]').fill(password);
        await form.locator('input#password_confirmation').fill(confirmation);
        await form.getByRole('button', { name: 'Update Password', exact: true }).click();

        const error = form.locator('#' + field + '__desc');
        await expect(error).toBeVisible();
        await expect(error).toHaveText(message);
        await expect(form.locator('.sk-fb__error')).toHaveCount(1);
    }
});

test('profile information shows its own current-password error', async ({ page }) => {
    await logIn(page);
    await page.goto('/profile');
    const form = page.getByRole('tabpanel').locator('form.sk-fb');

    await form.locator('input#email').fill('e2e-profile-change@example.test');
    await form.locator('input#current_password').fill('incorrect-fixture-input');
    await form.getByRole('button', { name: 'Update', exact: true }).click();

    await expect(form.locator('#current_password__desc')).toBeVisible();
    await expect(form.locator('#current_password__desc')).toHaveText('The password is incorrect.');
});

function runFixturePhp(code: string): string {
    return execFileSync('php', ['artisan', 'tinker', '--execute=' + code], {
        cwd: FIXTURE_DIR,
        encoding: 'utf8',
    }).trim();
}

test('the expired-password form shows its current-password and confirmation errors', async ({ page }) => {
    const expiredEmail = 'e2e-expired-password@example.test';
    const expirySetting = "app(Lvntr\\StarterKit\\Domain\\Setting\\SettingService::class)";
    const previousExpiry = Number(runFixturePhp("echo (int) " + expirySetting + "->getValue('auth.password_expiry_days', 0);"));
    if (!Number.isInteger(previousExpiry)) throw new Error('Could not read the fixture password expiry.');

    try {
        runFixturePhp(
            expirySetting + "->setValue('auth.password_expiry_days', '1'); " +
                "App\\Models\\User::where('email', '" + expiredEmail + "')->update(['password_changed_at' => now()->subDays(2)]);",
        );
        await logIn(page, expiredEmail);
        await page.goto('/password-expired');
        await expect(page).toHaveURL(/\/password-expired$/);
        const form = page.locator('form.auth-form');

        for (const { current, confirmation, field, message } of [
            { current: 'incorrect-fixture-input', confirmation: 'Valid-Example-2027!', field: 'current_password', message: /does not match your current password/i },
            { current: PASSWORD, confirmation: 'Other-Example-2027!', field: 'password_confirmation', message: /must match/i },
        ]) {
            await form.locator('input#current_password').fill(current);
            await form.locator('input#password').fill('Valid-Example-2027!');
            await form.locator('input#password_confirmation').fill(confirmation);
            await form.getByRole('button', { name: 'Update Password', exact: true }).click();

            const fieldError = form.locator('.auth-form__field')
                .filter({ has: page.locator('input#' + field) })
                .locator('.auth-form__error');
            await expect(fieldError).toBeVisible();
            await expect(fieldError).toHaveText(message);
            await expect(form.locator('.auth-form__error')).toHaveCount(1);
        }
    } finally {
        runFixturePhp(expirySetting + "->setValue('auth.password_expiry_days', '" + previousExpiry + "');");
    }
});
