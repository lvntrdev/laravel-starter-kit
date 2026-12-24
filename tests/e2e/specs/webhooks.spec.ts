import { createHmac } from 'node:crypto';
import { createServer, type IncomingHttpHeaders, type Server } from 'node:http';
import type { AddressInfo } from 'node:net';
import { test, expect } from '@playwright/test';
import { expectNoA11yViolations } from '../support/a11y';

/**
 * Settings > Webhooks against a receiver that runs inside this spec: the request
 * really arrives, its signature matches the secret the dialog showed once, and an
 * error answer leaves the delivery waiting for a retry.
 *
 * The fixture (scripts/bootstrap-fixture-app.sh) runs a queue worker and allows
 * private hosts; the kit's default refuses an address like 127.0.0.1.
 */
const EMAIL = process.env.E2E_ADMIN_EMAIL ?? 'e2e-admin@example.test';
const PASSWORD = process.env.E2E_ADMIN_PASSWORD ?? 'e2e-test-password-only';
const NEW_USER_PASSWORD = 'E2eSmoke!Test987';

let server: Server;
let answer = 200;
let received: { headers: IncomingHttpHeaders; body: string }[] = [];

test.beforeAll(async () => {
    server = createServer((request, response) => {
        const chunks: Buffer[] = [];
        request.on('data', (chunk: Buffer) => chunks.push(chunk));
        request.on('end', () => {
            received.push({ headers: request.headers, body: Buffer.concat(chunks).toString('utf8') });
            response.writeHead(answer, { 'Content-Type': 'text/html' }).end('<b>receiver says hi</b>');
        });
    });
    await new Promise<void>((resolve) => server.listen(0, '127.0.0.1', resolve));
});

test.afterAll(() => new Promise((resolve) => server.close(resolve)));

test('an endpoint gets a signed test event, and an error answer waits for a retry', async ({ page, context }) => {
    await context.grantPermissions(['clipboard-read', 'clipboard-write']);
    const name = `Receiver ${Date.now()}`;

    await page.goto('/login');
    await page.getByLabel('Email Address').fill(EMAIL);
    await page.getByLabel('Password', { exact: true }).fill(PASSWORD);
    await page.getByRole('button', { name: 'Sign In', exact: true }).click();
    await expect(page).not.toHaveURL(/\/login/);

    await page.goto('/settings?tab=webhooks');

    let secret = '';

    await test.step('add an endpoint and copy its secret', async () => {
        await page.getByRole('button', { name: 'Add endpoint' }).click();

        const form = page.getByRole('dialog', { name: 'Add endpoint' });
        await form.getByLabel('Name').fill(name);
        await form.getByLabel('URL').fill(`http://127.0.0.1:${(server.address() as AddressInfo).port}/in`);
        // The combobox itself is a hidden input under the visible label.
        await form.getByText('Select', { exact: true }).click();
        await page.getByRole('option', { name: 'User created' }).click();
        await page.keyboard.press('Escape');
        await expectNoA11yViolations(page, '[role="dialog"]');
        await form.getByRole('button', { name: 'Add endpoint' }).click();

        const secretDialog = page.getByRole('dialog', { name: 'Signing secret' });
        await secretDialog.getByRole('button', { name: 'Copy secret' }).first().click();
        secret = await page.evaluate(() => navigator.clipboard.readText());
        expect(secret).toMatch(/^whsec_/);
        await secretDialog.getByRole('button', { name: 'I have saved the secret' }).click();
        await expect(secretDialog).toBeHidden();
    });

    const endpoint = page.getByRole('row').filter({ hasText: name }).filter({ hasText: '127.0.0.1' });
    const deliveries = page.getByRole('row').filter({ hasText: name }).filter({ hasText: 'Test event' });
    const refresh = page.getByRole('button', { name: 'Refresh' });

    await test.step('a test event arrives with a valid signature', async () => {
        await endpoint.getByRole('button', { name: 'Send test' }).click();
        await expect.poll(() => received.length).toBe(1);

        const { headers, body } = received[0]!;
        const content = `${headers['webhook-id']}.${headers['webhook-timestamp']}.${body}`;
        const key = Buffer.from(secret.slice('whsec_'.length), 'base64');
        // Compared as a boolean, so a failure does not print the signature.
        expect(headers['webhook-signature'] === `v1,${createHmac('sha256', key).update(content).digest('base64')}`).toBe(true);
        expect(JSON.parse(body)).toMatchObject({ type: 'webhook.test', data: {} });

        await expect(async () => {
            await refresh.click();
            await expect(deliveries.first()).toContainText('Succeeded', { timeout: 1000 });
        }).toPass();
        await expect(deliveries.first()).toContainText('200');
        await expectNoA11yViolations(page, 'main');
    });

    await test.step('an error answer is kept and retried later', async () => {
        answer = 500;
        await endpoint.getByRole('button', { name: 'Send test' }).click();
        await expect.poll(() => received.length).toBe(2);

        await expect(async () => {
            await refresh.click();
            await expect(deliveries.first()).toContainText('500', { timeout: 1000 });
        }).toPass();
        await expect(deliveries).toHaveCount(2);
        await expect(deliveries.first()).toContainText('Pending');

        await deliveries.first().getByRole('button', { name: 'Delivery details' }).click();
        const detail = page.getByRole('dialog', { name: 'Delivery details' });
        await expect(detail).toContainText('The endpoint answered with HTTP 500.');
        await expect(detail.getByText('<b>receiver says hi</b>')).toBeVisible();
        await expect(detail.getByRole('button', { name: 'Send again' })).toBeDisabled();
        await expectNoA11yViolations(page, '[role="dialog"]');
        await page.keyboard.press('Escape');
    });

    await test.step('a finished delivery can be sent again', async () => {
        answer = 200;
        const first = received[0]!.headers['webhook-id'];
        await deliveries.last().getByRole('button', { name: 'Delivery details' }).click();
        await page.getByRole('dialog', { name: 'Delivery details' }).getByRole('button', { name: 'Send again' }).click();

        await expect.poll(() => received.length).toBe(3);
        expect(received[2]!.headers['webhook-id']).toBe(first);
        await page.keyboard.press('Escape');
    });

    // The installer ejects the User domain, so this is the app's own action and event.
    await test.step('a user created in the panel is reported', async () => {
        const email = `webhook-${Date.now()}@example.test`;
        await page.goto('/users');
        await page.getByRole('button', { name: 'Create User' }).click();

        const form = page.getByRole('dialog');
        await form.getByLabel('First Name').fill('Hook');
        await form.getByLabel('Last Name').fill('User');
        await form.getByLabel('Email').fill(email);
        await form.locator('#role__control').click();
        await page.getByRole('option', { name: 'Admin', exact: true }).click();
        await form.locator('#password').fill(NEW_USER_PASSWORD);
        await form.locator('#password_confirmation').fill(NEW_USER_PASSWORD);
        await form.getByRole('button', { name: 'Save' }).click();

        await expect.poll(() => received.length).toBe(4);
        expect(JSON.parse(received[3]!.body)).toMatchObject({ type: 'user.created', data: { email, roles: ['admin'] } });
        await page.goto('/settings?tab=webhooks');
    });

    await test.step('deleting the endpoint takes its deliveries along', async () => {
        await endpoint.getByRole('button', { name: 'More actions' }).click();
        await page.getByRole('menuitem', { name: 'Delete' }).click();
        await page.getByRole('alertdialog').getByRole('button', { name: 'Delete' }).click();

        await expect(endpoint).toHaveCount(0);
        await expect(deliveries).toHaveCount(0);
    });
});
