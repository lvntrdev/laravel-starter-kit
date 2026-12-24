import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { test, expect } from '@playwright/test';
import { expectNoA11yViolations } from '../support/a11y';

/**
 * Settings > Backups with the real spatie/laravel-backup: the fixture's queue
 * worker takes a backup, the archive is downloaded behind the password question
 * and opened, then deleted.
 *
 * The archive holds the fixture's .env, so the downloaded copy is removed even
 * when a check fails.
 */
const EMAIL = process.env.E2E_ADMIN_EMAIL ?? 'e2e-admin@example.test';
const PASSWORD = process.env.E2E_ADMIN_PASSWORD ?? 'e2e-test-password-only';

test('a backup is taken, downloaded with a password and deleted', async ({ page }) => {
    test.setTimeout(240_000);

    await page.goto('/login');
    await page.getByLabel('Email Address').fill(EMAIL);
    await page.getByLabel('Password', { exact: true }).fill(PASSWORD);
    await page.getByRole('button', { name: 'Sign In', exact: true }).click();
    await expect(page).not.toHaveURL(/\/login/);

    await page.goto('/settings?tab=backups');

    const start = page.getByRole('button', { name: 'Back up now' });

    // Only an upgraded app may lack the tab or the package; on a fresh one that is a failure.
    if (process.env.SK_UPGRADE_FROM) {
        await expect(page.getByRole('tab').first()).toBeVisible();
        test.skip((await page.getByRole('tab', { name: /^Backups/ }).count()) === 0, 'no Backups tab after the upgrade');

        const notInstalled = page.getByText('The backup package is not installed');
        await expect(start.or(notInstalled)).toBeVisible();
        test.skip(await notInstalled.isVisible(), 'spatie/laravel-backup is not installed');
    }

    await expect(start).toBeEnabled();

    const archives = page.getByRole('row').filter({ has: page.getByRole('button', { name: /^Download: / }) });
    const before = await archives.count();

    await test.step('start a backup and wait for its archive', async () => {
        await start.click();

        // The row count, not the status alone: an earlier run may already say "Completed".
        await expect(archives).toHaveCount(before + 1, { timeout: 60_000 });
        await expect(page.getByText('Completed', { exact: true })).toBeVisible();
        await expect(archives.first()).toContainText('Newest');
        await expectNoA11yViolations(page, 'main');
    });

    const label = await archives.first().getByRole('button', { name: /^Download: / }).getAttribute('aria-label');
    const name = label!.slice('Download: '.length);
    const question = page.getByRole('alertdialog');

    await test.step('download it after confirming the password', async () => {
        // Refused for a minute after the file was last written to.
        await expect(async () => {
            await page.getByRole('button', { name: `Download: ${name}` }).click();
            await expect(question).toContainText('the .env file with all keys', { timeout: 1_000 });
        }).toPass({ timeout: 90_000, intervals: [10_000] });
        await expectNoA11yViolations(page, '[role="alertdialog"]');
        await question.getByRole('button', { name: 'Download' }).click();

        const passwordDialog = page.getByRole('dialog', { name: 'Confirm Password' });
        await passwordDialog.getByLabel('Password', { exact: true }).fill(PASSWORD);
        await expectNoA11yViolations(page, '[role="dialog"]');

        const downloading = page.waitForEvent('download');
        await passwordDialog.getByRole('button', { name: 'Confirm' }).click();
        const download = await downloading;

        try {
            expect(download.suggestedFilename()).toBe(name);

            const file = await download.path();
            expect(readFileSync(file).subarray(0, 4).toString('latin1')).toBe('PK\x03\x04');

            const entries = execFileSync('unzip', ['-Z1', file], { encoding: 'utf8' }).split('\n');
            const dump = entries.find((entry) => /^db-dumps\/.+\.sql$/.test(entry));
            expect(dump, 'the archive holds a database dump').toBeDefined();

            const sql = execFileSync('unzip', ['-p', file, dump!], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 });
            // Compared as booleans, so a failure does not print the database.
            expect(/CREATE TABLE.+["`]users["`]/.test(sql), 'the dump creates the users table').toBe(true);
            expect(sql.includes(EMAIL), 'the dump holds this app’s rows').toBe(true);
        } finally {
            await download.delete();
        }
    });

    await test.step('delete it', async () => {
        await page.getByRole('button', { name: `Delete: ${name}` }).click();
        await expect(question).toContainText('This is your newest backup.');
        await question.getByRole('button', { name: 'Delete' }).click();

        await expect(archives).toHaveCount(before);
        await expect(page.getByRole('button', { name: `Download: ${name}` })).toHaveCount(0);
    });
});
