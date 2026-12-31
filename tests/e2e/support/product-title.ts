import type { Locator } from '@playwright/test';

// The language label can be a name, a badge or a flag. The locale stays on the tab.
export function titleTab(form: Locator, locale: 'en' | 'tr'): Locator {
    return form.getByRole('tablist', { name: 'Title', exact: true }).locator(`[role="tab"][lang="${locale}"]`);
}

export async function fillTitle(form: Locator, locale: 'en' | 'tr', value: string): Promise<void> {
    await titleTab(form, locale).click();
    await form.locator('#title').fill(value);
}
