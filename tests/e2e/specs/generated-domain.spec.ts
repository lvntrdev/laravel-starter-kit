import { readFileSync } from 'node:fs';
import { test, expect, type Locator, type Page } from '@playwright/test';

/**
 * The Products screens that scripts/bootstrap-fixture-app.sh generates with
 * `make:sk-domain` (title:translatable, price:decimal, gallery:media, CSV export),
 * used exactly as generated. The edit form has uploads, so it is sent as a
 * multipart PUT: every save below also changes or checks a plain field, or a
 * request whose body was lost would look like "the files stayed".
 */
const EMAIL = process.env.E2E_ADMIN_EMAIL ?? 'e2e-admin@example.test';
const PASSWORD = process.env.E2E_ADMIN_PASSWORD ?? 'e2e-test-password-only';

// A real image: the generated request reads the content, not only the name.
const PNG = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
    'base64',
);

// Only a fresh install gets the domain.
test.skip(!!process.env.SK_UPGRADE_FROM, 'the upgrade fixture has no generated domain');

const fileNames = (dialog: Locator) => dialog.locator('.sk-fb__file-name');

async function fillTitle(dialog: Locator, locale: 'EN' | 'TR', value: string): Promise<void> {
    await dialog.getByRole('tab', { name: locale }).click();
    await dialog.locator('#title').fill(value);
}

async function openEdit(page: Page, title: string): Promise<Locator> {
    await page.getByRole('row').filter({ hasText: title }).getByRole('button', { name: 'Edit' }).click();

    const dialog = page.getByRole('dialog');
    // The form loads the record itself; the title is there once it arrived.
    await expect(dialog.locator('#title')).toHaveValue(title);

    return dialog;
}

/** Takes the file off the list; the server deletes it when the form is saved. */
async function removeFile(page: Page, dialog: Locator, name: string): Promise<void> {
    await dialog.locator('.sk-fb__file-item', { hasText: name }).locator('.sk-fb__file-remove').click();
    await page.getByRole('alertdialog').getByRole('button', { name: 'Delete' }).click();
    await expect(fileNames(dialog).filter({ hasText: name })).toHaveCount(0);
}

async function save(page: Page, dialog: Locator, button: 'Save' | 'Update', message: string): Promise<void> {
    await dialog.getByRole('button', { name: button }).click();
    await expect(page.getByText(message)).toBeVisible();
    await expect(dialog).toBeHidden();
}

test('a generated domain keeps its translations and files, and lists, sorts, searches and exports', async ({ page }) => {
    const unique = Date.now();
    const lamp = `Lamp ${unique}`;
    const lampTr = `Lamba ${unique}`;
    const renamed = `Desk lamp ${unique}`;
    const table = `Table ${unique}`;

    await page.goto('/login');
    await page.getByLabel('Email Address').fill(EMAIL);
    await page.getByLabel('Password', { exact: true }).fill(PASSWORD);
    await page.getByRole('button', { name: 'Sign In', exact: true }).click();
    await expect(page).not.toHaveURL(/\/login/);

    await page.goto('/products');

    await test.step('create a record with two languages and two files', async () => {
        await page.getByRole('button', { name: 'Create', exact: true }).click();
        const dialog = page.getByRole('dialog');

        await fillTitle(dialog, 'EN', lamp);
        await fillTitle(dialog, 'TR', lampTr);
        await dialog.getByRole('spinbutton').pressSequentially('12');
        await dialog.locator('#gallery').setInputFiles([
            { name: 'first.png', mimeType: 'image/png', buffer: PNG },
            { name: 'second.png', mimeType: 'image/png', buffer: PNG },
        ]);
        await save(page, dialog, 'Save', 'Record created.');
    });

    await test.step('an edit that leaves the files alone keeps both, and the other language', async () => {
        await page.reload();
        let dialog = await openEdit(page, lamp);
        await expect(fileNames(dialog)).toHaveText(['first.png', 'second.png']);

        await fillTitle(dialog, 'EN', renamed);
        await save(page, dialog, 'Update', 'Record updated.');

        await page.reload();
        dialog = await openEdit(page, renamed);
        await expect(fileNames(dialog)).toHaveText(['first.png', 'second.png']);
        await dialog.getByRole('tab', { name: 'TR' }).click();
        await expect(dialog.locator('#title')).toHaveValue(lampTr);
        await expect(dialog.getByRole('spinbutton')).toHaveValue('12');
    });

    await test.step('removing one file leaves the other', async () => {
        await page.reload();
        let dialog = await openEdit(page, renamed);
        await removeFile(page, dialog, 'first.png');
        await save(page, dialog, 'Update', 'Record updated.');

        await page.reload();
        dialog = await openEdit(page, renamed);
        await expect(fileNames(dialog)).toHaveText(['second.png']);
    });

    await test.step('removing the last file leaves none', async () => {
        await page.reload();
        let dialog = await openEdit(page, renamed);
        await removeFile(page, dialog, 'second.png');
        await save(page, dialog, 'Update', 'Record updated.');

        await page.reload();
        dialog = await openEdit(page, renamed);
        await expect(fileNames(dialog)).toHaveCount(0);
    });

    // Cells of the Title column, in table order.
    const titles = page.locator('tbody tr').getByText(new RegExp(`${unique}$`));

    await test.step('sort by title', async () => {
        await page.reload();
        await page.getByRole('button', { name: 'Create', exact: true }).click();
        const dialog = page.getByRole('dialog');
        await fillTitle(dialog, 'EN', table);
        await dialog.getByRole('spinbutton').pressSequentially('40');
        await save(page, dialog, 'Save', 'Record created.');

        const header = page.getByRole('columnheader', { name: 'Title' });
        // Newest first until a header is clicked.
        await expect(titles).toHaveText([table, renamed]);
        await header.click();
        await expect(titles).toHaveText([renamed, table]);
        await header.click();
        await expect(titles).toHaveText([table, renamed]);
    });

    await test.step('search by title, in the language the table does not show', async () => {
        await page.getByPlaceholder('Search').first().fill(lampTr);
        await expect(titles).toHaveText([renamed]);
    });

    await test.step('the CSV has the rows of the table', async () => {
        const [download] = await Promise.all([
            page.waitForEvent('download'),
            page.getByRole('button', { name: 'Export CSV' }).click(),
        ]);
        const csv = readFileSync(await download.path(), 'utf8');
        const [header, row, ...rest] = csv.replace(/^\uFEFF/, '').trimEnd().split('\n');

        expect(download.suggestedFilename()).toMatch(/^products-.+\.csv$/);
        expect(header).toBe('ID,Title,Price,"Created At"');
        expect(row).toMatch(new RegExp(`,"${renamed}",12(\\.00)?,`)); // MySQL keeps the zeros
        // The export follows the search, so the other record is not in it.
        expect(rest).toEqual([]);
    });
});
