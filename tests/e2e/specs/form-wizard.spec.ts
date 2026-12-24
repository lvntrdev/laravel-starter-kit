import { test, expect, type Page, type Request, type Response } from '@playwright/test';
import { expectNoA11yViolations } from '../support/a11y';

/**
 * A multi-step form (`FB.wizard()`) against real server rules: the page
 * scripts/e2e/fixtures/ProductWizard.vue, which saves through the generated
 * Product module. "Next" sends the save route a validation-only request, so the
 * checks below count records as well as looking at the screen: a step check that
 * saved would still move on. From the second step on, every value the store
 * route requires is filled in, so nothing but the kit stops such a save.
 */
const EMAIL = process.env.E2E_ADMIN_EMAIL ?? 'e2e-admin@example.test';
const PASSWORD = process.env.E2E_ADMIN_PASSWORD ?? 'e2e-test-password-only';

// A real image: the generated request reads the content, not only the name.
const PNG = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
    'base64',
);

// Only a fresh install gets the Product module and the wizard page.
test.skip(!!process.env.SK_UPGRADE_FROM, 'the upgrade fixture has no generated domain');

const stepTab = (page: Page, name: string) => page.locator('.sk-fb__steps [data-pc-name="step"]').getByRole('tab', { name });
const panel = (page: Page, key: string) => page.locator(`[data-sk-step="${key}"]`);
const button = (page: Page, name: string) => page.getByRole('button', { name, exact: true });

async function fillTitle(page: Page, locale: 'EN' | 'TR', value: string): Promise<void> {
    await panel(page, 'general').getByRole('tab', { name: locale, exact: true }).click();
    await page.locator('#title').fill(value);
}

/** The products table as the server lists it, newest first. */
async function records(page: Page): Promise<{ total: number; data: Array<{ id: number; title_current: string }> }> {
    const response = await page.request.get('/products/dt', { headers: { Accept: 'application/json' } });
    expect(response.ok()).toBe(true);

    return (await response.json()).data;
}

const recordCount = async (page: Page) => (await records(page)).total;

const isProductWrite = (request: Request) =>
    request.method() !== 'GET' && /^\/products(\/\d+)?$/.test(new URL(request.url()).pathname);

/** Runs `action` and returns the server's answer to the step check it starts. */
async function stepCheck(page: Page, action: () => Promise<void>): Promise<Response> {
    const [response] = await Promise.all([page.waitForResponse((r) => isProductWrite(r.request())), action()]);

    expect(response.request().headers()['precognition']).toBe('true');
    expect(response.headers()['precognition']).toBe('true');

    return response;
}

test('a multi-step form checks each step on the server and saves once, at the end', async ({ page }) => {
    const unique = Date.now();
    const lamp = `Wizard lamp ${unique}`;
    const lampTr = `Sihirbaz lamba ${unique}`;
    const renamed = `Wizard desk lamp ${unique}`;

    /** Requests that really write: no validation header on them. */
    const saves: string[] = [];
    page.on('request', (request) => {
        if (isProductWrite(request) && !request.headers()['precognition']) saves.push(request.method());
    });

    await page.goto('/login');
    await page.getByLabel('Email Address').fill(EMAIL);
    await page.getByLabel('Password', { exact: true }).fill(PASSWORD);
    await page.getByRole('button', { name: 'Sign In', exact: true }).click();
    await expect(page).not.toHaveURL(/\/login/);

    const before = await recordCount(page);
    await page.goto('/product-wizard');

    await test.step('an empty title keeps the user on the first step', async () => {
        await expect(panel(page, 'general')).toBeVisible();
        await expect(stepTab(page, 'Price')).toBeDisabled();
        await expect(button(page, 'Save')).toHaveCount(0);

        const response = await stepCheck(page, () => button(page, 'Next').click());

        expect(response.status()).toBe(422);
        // The price is empty too, but it is not on this step.
        expect(Object.keys((await response.json()).errors)).toEqual(['title.en']);
        await expect(panel(page, 'general').getByText('The Title (English) field is required.')).toBeVisible();
        await expect(panel(page, 'price')).toBeHidden();
    });

    await test.step('Enter on the first step checks it and moves on without saving', async () => {
        await fillTitle(page, 'TR', lampTr);
        await fillTitle(page, 'EN', lamp);

        const response = await stepCheck(page, () => page.locator('#title').press('Enter'));

        expect(response.status()).toBe(204);
        await expect(panel(page, 'price')).toBeVisible();
        await expect(panel(page, 'general')).toBeHidden();
        expect(await recordCount(page)).toBe(before);
    });

    await test.step('a valid step moves on and saves nothing', async () => {
        await panel(page, 'price').getByRole('spinbutton').pressSequentially('12');

        const response = await stepCheck(page, () => button(page, 'Next').click());

        expect(response.status()).toBe(204);
        await expect(panel(page, 'files')).toBeVisible();
        expect(await recordCount(page)).toBe(before);
    });

    const fileNames = panel(page, 'files').locator('.sk-fb__file-name');

    await test.step('a picked file is still there after going back and forward', async () => {
        await page.locator('#gallery').setInputFiles({ name: 'lamp.png', mimeType: 'image/png', buffer: PNG });
        await expect(fileNames).toHaveText(['lamp.png']);

        await button(page, 'Previous').click();
        await expect(panel(page, 'price').getByRole('spinbutton')).toHaveValue('12');
        await expect(fileNames).toBeHidden();
        await stepCheck(page, () => button(page, 'Next').click());

        await expect(fileNames).toBeVisible();
        await expect(fileNames).toHaveText(['lamp.png']);
        expect(await recordCount(page)).toBe(before);
        expect(saves).toEqual([]);
    });

    let id = 0;

    await test.step('the last step saves one record with every value and the file', async () => {
        await button(page, 'Save').click();
        await expect(page.getByText('Record created.')).toBeVisible();

        expect(saves).toEqual(['POST']);
        expect(await recordCount(page)).toBe(before + 1);

        id = (await records(page)).data.find((row) => row.title_current === lamp)!.id;

        expect(await record(page, id)).toEqual({ title: { en: lamp, tr: lampTr }, price: 12, files: ['lamp.png'] });
    });

    await test.step('editing opens any step and saves from the first one', async () => {
        await page.goto(`/product-wizard/${id}`);
        await expect(page.locator('#title')).toHaveValue(lamp);

        await stepTab(page, 'Files').click();
        await expect(fileNames).toHaveText(['lamp.png']);
        await stepTab(page, 'Price').click();
        await expect(panel(page, 'price').getByRole('spinbutton')).toHaveValue('12');
        // On this step of an unchanged record. The language switch, the upload hint, error
        // texts and the "unsaved changes" note are too pale on every kit form, not only here.
        await expectNoA11yViolations(page);
        await stepTab(page, 'General').click();

        await fillTitle(page, 'EN', renamed);
        await button(page, 'Update').click();
        await expect(page.getByText('Record updated.')).toBeVisible();

        expect(saves).toEqual(['POST', 'PUT']);
        expect(await recordCount(page)).toBe(before + 1);
        expect(await record(page, id)).toEqual({ title: { en: renamed, tr: lampTr }, price: 12, files: ['lamp.png'] });
    });
});

/** What the server has stored, read through the module's own data route. */
async function record(page: Page, id: number): Promise<{ title: Record<string, string>; price: number; files: string[] }> {
    const response = await page.request.get(`/products/${id}/data`, { headers: { Accept: 'application/json' } });
    const { product } = (await response.json()).data;

    return {
        title: product.title,
        price: Number(product.price),
        files: product.gallery_media.map((media: { name: string }) => media.name),
    };
}
