import { beforeEach, describe, expect, it, vi } from 'vitest';

const pending: Array<{ resolve: (value: unknown) => void; reject: (reason?: unknown) => void }> = [];

vi.mock('../useApi', () => ({
    useApi: () => ({ get: () => new Promise((resolve, reject) => pending.push({ resolve, reject })) }),
}));
vi.mock('../useRefreshBus', () => ({ useRefreshBus: () => ({ refresh: vi.fn() }) }));

const { useDialog } = await import('../useDialog');

const First = { name: 'First', render: () => null };
const Second = { name: 'Second', render: () => null };

describe('useDialog — late openAsync responses', () => {
    beforeEach(() => {
        pending.length = 0;
    });

    it('applies the response of the dialog that is still open', async () => {
        const dialog = useDialog();
        const opening = dialog.openAsync(First, '/one');
        expect(dialog.state.loading).toBe(true);
        pending[0].resolve({ id: 1 });
        await opening;

        expect(dialog.state.props).toMatchObject({ data: { id: 1 } });
        expect(dialog.state.loading).toBe(false);
    });

    it('does not overwrite a newer dialog, or end its loading state', async () => {
        const dialog = useDialog();
        const first = dialog.openAsync(First, '/one');
        const second = dialog.openAsync(Second, '/two');
        pending[0].resolve({ id: 1 });
        await first;

        expect(dialog.state.props).toEqual({});
        expect(dialog.state.loading).toBe(true);

        pending[1].resolve({ id: 2 });
        await second;
        expect(dialog.state.props).toMatchObject({ data: { id: 2 } });
    });

    it('does not close a newer dialog when the older request fails', async () => {
        const dialog = useDialog();
        const first = dialog.openAsync(First, '/one');
        dialog.open(Second, { id: 2 });
        pending[0].reject(new Error('500'));
        await first;

        expect(dialog.state.visible).toBe(true);
        expect(dialog.state.props).toMatchObject({ id: 2 });
    });

    it('leaves a dialog the user closed alone', async () => {
        const dialog = useDialog();
        const first = dialog.openAsync(First, '/one');
        dialog.close();
        pending[0].resolve({ id: 1 });
        await first;

        expect(dialog.state.visible).toBe(false);
        expect(dialog.state.props).toEqual({});
    });
});
