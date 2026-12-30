import { test, expect } from '@playwright/test';
import { expectNoA11yViolations } from '../support/a11y';

/**
 * Critical-path admin smoke test.
 *
 * Scope: login → create user → assign a non-admin role → change one
 * reversible settings field → logout. This is deliberately narrow — see
 * plan-docs/2026-09-06-playwright-e2e-smoke.md for what is explicitly out of
 * scope (full page coverage, cross-browser, visual regression).
 *
 * All steps share a single authenticated browser context/page (one `test()`,
 * sequential `test.step()` blocks) rather than being split into independent
 * tests, so a later step can rely on state a prior step created (the user
 * created in step 2 is the one edited in step 3).
 *
 * Credentials match scripts/e2e/fixtures/E2eAdminSeeder.php's defaults,
 * overridable via the same env vars the seeder reads.
 */
const ADMIN_EMAIL = process.env.E2E_ADMIN_EMAIL ?? 'e2e-admin@example.test';
const ADMIN_PASSWORD = process.env.E2E_ADMIN_PASSWORD ?? 'e2e-test-password-only';

// Strong enough to satisfy Password::defaults() (min 10, mixed case, numbers, symbols).
const NEW_USER_PASSWORD = 'E2eSmoke!Test987';

test('login, create user, assign role, update settings, logout', async ({ page }) => {
    const unique = Date.now();
    const newUserEmail = `e2e-smoke-user-${unique}@example.test`;
    const newUserFirstName = 'Smoke';
    const newUserLastName = `User${unique}`;

    await test.step('log in with the seeded admin', async () => {
        await page.goto('/login');
        await expectNoA11yViolations(page);

        // Both fields are reached through their <label>. PrimeVue's <Password>
        // puts a bare `id` on its wrapper div, so Login.vue must pass
        // `input-id` — if that regresses, the label stops resolving and this
        // step fails.
        await page.getByLabel('Email Address').fill(ADMIN_EMAIL);
        await page.getByLabel('Password', { exact: true }).fill(ADMIN_PASSWORD);

        await page.getByRole('button', { name: 'Sign In', exact: true }).click();

        await expect(page).not.toHaveURL(/\/login/);
    });

    // Both runtime themes use AdminLayout's shared header. Switch only the
    // CSS scope here, without changing the application's appearance settings.
    for (const theme of ['main', 'aura']) {
        await test.step(`open header search and restore focus in ${theme}`, async () => {
            await page.goto('/users');
            const search = page.locator('.admin-header').getByRole('button', { name: /^Search/ });
            await expect(search).toBeVisible();
            await page.evaluate((name) => {
                if (name === 'main') document.documentElement.removeAttribute('data-sk-theme');
                else document.documentElement.dataset.skTheme = name;
            }, theme);

            await expect(search.locator('.pi-search')).toBeVisible();
            await search.click();
            const input = page.getByRole('dialog').getByRole('combobox', { name: 'Search' });
            await expect(input).toBeFocused();
            await input.press('Escape');
            await expect(input).toBeHidden();
            await expect(search).toBeFocused();
        });
    }

    await test.step('long forms scroll inside the panel without extra space below the footer', async () => {
        await page.goto('/sk-components?tab=forms');
        const content = page.locator('.admin-content');
        await expect(content.locator('.sk-fb__label .sr-only').last()).toBeAttached();

        for (const theme of ['main', 'aura']) {
            const overflow = await content.evaluate((panel, name) => {
                const root = document.documentElement;
                if (name === 'main') root.removeAttribute('data-sk-theme');
                else root.dataset.skTheme = name;

                // Measure at the top, before scrolling brings the last required label into view.
                panel.scrollTop = 0;
                return {
                    panel: panel.scrollHeight - panel.clientHeight,
                    document: root.scrollHeight - root.clientHeight,
                };
            }, theme);
            expect(overflow.panel, theme).toBeGreaterThan(0);
            expect(overflow.document, theme).toBeLessThanOrEqual(1);

            const picker = content.locator('.p-datepicker:visible').first();
            const date = picker.locator('.p-datepicker-input');
            const icon = picker.locator('.p-datepicker-input-icon-container');
            await expect(icon).toBeVisible();
            await expect(date).toHaveCSS('border-top-width', '1px');
            const radius = await content.locator('input.p-inputtext:visible').first().evaluate((el) => getComputedStyle(el).borderTopRightRadius);
            await expect(date).toHaveCSS('border-top-right-radius', radius);
            const inset = await picker.evaluate((el) => {
                const input = el.querySelector('.p-datepicker-input')!.getBoundingClientRect();
                const icon = el.querySelector('.p-datepicker-input-icon-container')!.getBoundingClientRect();
                return input.right - icon.right;
            });
            expect(inset, theme).toBeGreaterThanOrEqual(0);
            expect(inset, theme).toBeLessThan(32);
        }
    });

    await test.step('create a uniquely-named user and confirm it lists', async () => {
        await page.goto('/users');

        // Exactly one "Create User" trigger is visible at a time regardless
        // of active theme (datatable toolbar button in `aura`, page-action
        // header button otherwise) — both use the same translated label.
        await page.getByRole('button', { name: 'Create User' }).click();

        const dialog = page.getByRole('dialog');
        await expect(dialog).toBeVisible();
        await expect(dialog.getByRole('heading', { name: 'Create User' })).toBeVisible();
        await expect(dialog.locator('.sk-dlg__lead, .sk-dlg__subtitle, .sk-avatar-trigger')).toHaveCount(0);
        await expect(dialog.getByRole('button', { name: 'Cancel' })).toHaveClass(/p-button-outlined/);
        const background = await dialog.evaluate((element) => getComputedStyle(element).backgroundColor);
        await expect(dialog.locator('.sk-dlg__head')).toHaveCSS('background-color', background);
        await expect(dialog.locator('.sk-fb__actions')).toHaveCSS('background-color', background);
        await expectNoA11yViolations(page, '[role="dialog"]');

        await dialog.getByLabel('First Name').fill(newUserFirstName);
        await dialog.getByLabel('Last Name').fill(newUserLastName);
        await dialog.getByLabel('Email').fill(newUserEmail);

        // Give it the Admin role here so the next step's role change to the
        // non-admin "User" role is a real, observable transition rather than
        // a no-op re-selection of whatever the form defaulted to.
        // `getByLabel('Role')` won't match: PrimeVue's Select sets its own
        // aria-label (mirroring the placeholder/value) on the combobox, which
        // wins over the external `<label for>` per the accessible-name
        // algorithm even though the id/for pairing is correct. Target the
        // real control via FormBuilder's stable `<key>__control` id instead.
        await dialog.locator('#role__control').click();
        await page.getByRole('option', { name: 'Admin', exact: true }).click();

        // Plain <InputText> here (no PrimeVue <Password> wrapper — this form doesn't
        // set `.feedback()`), so the field's stable id IS the field key directly. The
        // <label> also renders a "required" indicator as sibling text, which becomes
        // part of the accessible name ("Password required"), so an exact getByLabel
        // match on "Password" alone doesn't work — select by id instead.
        await dialog.locator('#password').fill(NEW_USER_PASSWORD);
        await dialog.locator('#password_confirmation').fill(NEW_USER_PASSWORD);

        await dialog.getByRole('button', { name: 'Save' }).click();

        await expect(page.getByText('User created successfully.')).toBeVisible();
        await expect(dialog).toBeHidden();

        await expect(page.getByText(newUserEmail)).toBeVisible();
        await expectNoA11yViolations(page);
    });

    await test.step('assign that user a non-admin role and confirm it persisted', async () => {
        const row = page.getByRole('row', { name: new RegExp(newUserEmail) });
        await expect(row).toBeVisible();

        await row.getByRole('button', { name: 'Edit' }).click();

        const dialog = page.getByRole('dialog');
        await expect(dialog).toBeVisible();

        const header = dialog.locator('.sk-dlg__head');
        await expect(header.getByRole('heading', { name: 'Edit User' })).toBeVisible();
        await expect(header.locator('.sk-avatar-trigger')).toHaveText('SU');
        const passwordToggle = dialog.getByRole('button', { name: 'Change password' });
        await expect(passwordToggle).toHaveAttribute('aria-expanded', 'false');
        await expect(dialog.locator('#password')).toHaveCount(0);
        await passwordToggle.click();
        await dialog.locator('#password').fill('Discarded1!');
        await dialog.locator('#password_confirmation').fill('Discarded1!');
        await passwordToggle.click();
        await passwordToggle.click();
        await expect(dialog.locator('#password')).toHaveValue('');
        await expect(dialog.locator('#password_confirmation')).toHaveValue('');
        await passwordToggle.click();

        // See the create-user step above for why `getByLabel('Role')` doesn't work here.
        await dialog.locator('#role__control').click();
        await page.getByRole('option', { name: 'User', exact: true }).click();

        await dialog.getByRole('button', { name: 'Save changes' }).click();

        await expect(page.getByText('User updated successfully.')).toBeVisible();
        await expect(dialog).toBeHidden();

        const updatedRow = page.getByRole('row', { name: new RegExp(newUserEmail) });
        await expect(updatedRow.getByText('User', { exact: true })).toBeVisible();
    });

    await test.step('save the current search as a named view and re-apply it', async () => {
        const searchBox = page.getByPlaceholder('Search').first();
        await searchBox.fill(newUserEmail);
        await expect(page.getByRole('row', { name: new RegExp(newUserEmail) })).toBeVisible();

        const viewName = `Smoke view ${unique}`;
        await page.getByRole('button', { name: 'Saved views' }).click();
        await page.getByRole('textbox', { name: 'View name' }).fill(viewName);
        await page.getByRole('button', { name: 'Save current view' }).click();
        await expectNoA11yViolations(page, '.sk-dt-colmenu');
        await page.keyboard.press('Escape');

        await searchBox.fill('');
        await page.getByRole('button', { name: 'Saved views' }).click();
        await page.getByRole('button', { name: viewName, exact: true }).click();

        await expect(searchBox).toHaveValue(newUserEmail);
        await expect(page.getByRole('row', { name: new RegExp(newUserEmail) })).toBeVisible();
    });

    await test.step('change one harmless reversible settings field and confirm the success flash', async () => {
        await page.goto('/settings');

        // "General" is the first tab and active by default; click defensively
        // in case that default ever changes.
        const generalTab = page.getByRole('tab', { name: 'General' });
        if (await generalTab.isVisible().catch(() => false)) {
            await generalTab.click();
        }

        await expectNoA11yViolations(page);

        const taglineValue = `E2E smoke run ${unique}`;
        await page.getByLabel('Tagline / Description').fill(taglineValue);

        await page.getByRole('button', { name: 'Update' }).click();

        await expect(page.getByText('General settings updated.')).toBeVisible();
    });

    await test.step('log out and confirm the redirect to /login', async () => {
        // The header user-menu trigger shows the logged-in admin's full name
        // (seeded as first_name "E2E" / last_name "Admin" by E2eAdminSeeder).
        await page.getByRole('button', { name: 'E2E Admin' }).click();
        await page.getByRole('menuitem', { name: 'Logout' }).click();

        await expect(page).toHaveURL(/\/login/);
    });
});
