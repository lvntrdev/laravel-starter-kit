import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test, expect } from '@playwright/test';
import { expectNoA11yViolations } from '../support/a11y';

/**
 * Settings > Failed jobs with two rows from scripts/e2e/fixtures/E2EAdminSeeder.php:
 * one that goes back to the queue and is run by the fixture's worker, and one on
 * the "sync" connection, which a retry would lose.
 */
const EMAIL = process.env.E2E_ADMIN_EMAIL ?? 'e2e-admin@example.test';
const PASSWORD = process.env.E2E_ADMIN_PASSWORD ?? 'e2e-test-password-only';
// Same default as scripts/bootstrap-fixture-app.sh; CI exports E2E_FIXTURE_DIR.
const FIXTURE_DIR = process.env.E2E_FIXTURE_DIR ?? join(tmpdir(), 'sk-e2e-fixture');

/** How often the worker has finished the retryable job. */
function finishedRuns(): number {
    const log = readFileSync(join(FIXTURE_DIR, 'storage/logs/e2e-worker.log'), 'utf8');

    return log.split('\n').filter((line) => line.includes('E2E retryable job') && line.includes('DONE')).length;
}

// The spec removes both rows, so every attempt puts them back first.
test.beforeEach(() => {
    execFileSync('php', ['artisan', 'db:seed', '--class=Database\\Seeders\\E2EAdminSeeder', '--force', '--no-interaction'], {
        cwd: FIXTURE_DIR,
        stdio: 'inherit',
    });
});

test('a failed job is retried, one that would be lost is not, and the rest is deleted', async ({ page }) => {
    await page.goto('/login');
    await page.getByLabel('Email Address').fill(EMAIL);
    await page.getByLabel('Password', { exact: true }).fill(PASSWORD);
    await page.getByRole('button', { name: 'Sign In', exact: true }).click();
    await expect(page).not.toHaveURL(/\/login/);

    await page.goto('/settings?tab=failed_jobs');

    // Only an upgraded app may lack the tab; on a fresh one that is a failure.
    if (process.env.SK_UPGRADE_FROM) {
        await expect(page.getByRole('tab').first()).toBeVisible();
        test.skip((await page.getByRole('tab', { name: /^Failed jobs/ }).count()) === 0, 'no Failed jobs tab after the upgrade');
    }

    const retryable = page.getByRole('row').filter({ hasText: 'E2E retryable job' });
    const sync = page.getByRole('row').filter({ hasText: 'E2E sync job' });
    const question = page.getByRole('alertdialog');

    await expect(retryable).toHaveCount(1);
    await expect(sync).toHaveCount(1);
    await expectNoA11yViolations(page, 'main');

    await test.step('a retried job leaves the table and really runs', async () => {
        const before = finishedRuns();

        await retryable.getByRole('button', { name: 'Retry' }).click();
        await expect(question).toContainText('"E2E retryable job" will be put back on its queue');
        await expectNoA11yViolations(page, '[role="alertdialog"]');
        await question.getByRole('button', { name: 'Retry' }).click();

        await expect(retryable).toHaveCount(0);
        await expect.poll(finishedRuns, { timeout: 15_000 }).toBe(before + 1);
    });

    await test.step('a job on the sync connection cannot be retried', async () => {
        const retry = sync.getByRole('button', { name: 'Retry' });
        await expect(retry).toBeDisabled();
        await expect(retry).toHaveAccessibleDescription(/its queue connection does not keep jobs/);

        await sync.getByRole('button', { name: 'Show details' }).click();
        const detail = page.getByRole('dialog', { name: 'Failed job details' });
        await expect(detail).toContainText('E2E sync job: the service did not answer.');
        await expect(detail).toContainText('This job cannot be retried');
        await expectNoA11yViolations(page, '[role="dialog"]');
        await page.keyboard.press('Escape');
        await expect(detail).toBeHidden();
    });

    await test.step('delete all empties the table', async () => {
        const deleteAll = page.getByRole('button', { name: 'Delete all' });
        await deleteAll.click();
        await question.getByRole('button', { name: 'Delete all' }).click();
        await expect(question).toBeHidden();

        await expect(sync).toHaveCount(0);
        // Both bulk buttons lock once nothing is left; the retried job did not come back either.
        await expect(deleteAll).toBeDisabled();
        await expect(page.getByRole('button', { name: 'Retry all' })).toBeDisabled();
    });
});
