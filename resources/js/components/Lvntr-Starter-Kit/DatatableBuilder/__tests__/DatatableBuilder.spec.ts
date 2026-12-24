import { describe, it, expect } from 'vitest';
import { DB } from '../core';

// ── DatatableBuilder chain — column visibility / lock, route requirement ──────

describe('DB.column() — visible / locked', () => {
    it('is visible and unlocked by default', () => {
        const col = DB.column().key('name').build();

        expect(col.visible).toBeUndefined();
        expect(col.locked).toBeUndefined();
    });

    it('.hidden() starts the column hidden (enable-able from the column menu)', () => {
        const col = DB.column().key('email').hidden().build();

        expect(col.visible).toBe(false);
    });

    it('.visible(false) explicitly hides the column', () => {
        const col = DB.column().key('created_at').visible(false).build();

        expect(col.visible).toBe(false);
    });

    it('.locked() pins the column so it cannot be hidden from the column menu', () => {
        const col = DB.column().key('id').locked().build();

        expect(col.locked).toBe(true);
    });

    it('throws without a key', () => {
        expect(() => DB.column().label('No key').build()).toThrow('Column must have a key');
    });
});

describe('DB.table() — route + columns', () => {
    it('requires a route to build', () => {
        expect(() => DB.table().build()).toThrow('DataTable must have a route');
    });

    it('addColumns() carries built column configs through', () => {
        const cfg = DB.table()
            .route('/api/admin/users/dt')
            .addColumns(DB.column().key('id').locked(), DB.column().key('email').hidden())
            .build();

        expect(cfg.columns).toHaveLength(2);
        expect(cfg.columns[0].locked).toBe(true);
        expect(cfg.columns[1].visible).toBe(false);
    });
});

describe('DB.table() — .message()', () => {
    it('defaults a string message to the info severity', () => {
        const config = DB.table().route('/dt').addColumns(DB.column().key('id')).message('users.notice').build();

        expect(config.message).toEqual({ text: 'users.notice', severity: 'info' });
    });

    it('takes the severity as the second argument', () => {
        const config = DB.table()
            .route('/dt')
            .addColumns(DB.column().key('id'))
            .message('users.notice', 'warn')
            .build();

        expect(config.message?.severity).toBe('warn');
    });

    it('accepts a full config object, whose own severity wins over the default', () => {
        const config = DB.table()
            .route('/dt')
            .addColumns(DB.column().key('id'))
            .message({ text: 'users.quota', severity: 'danger', closable: true })
            .build();

        expect(config.message).toEqual({ text: 'users.quota', severity: 'danger', closable: true });
    });
});

describe('DB.table().exportable()', () => {
    const build = (arg: Parameters<ReturnType<typeof DB.table>['exportable']>[0]) =>
        DB.table().route('/dt').addColumns(DB.column().key('id')).exportable(arg).build();

    it('is off by default', () => {
        expect(DB.table().route('/dt').addColumns(DB.column().key('id')).build().exportUrl).toBeUndefined();
    });

    it('takes a plain string', () => {
        expect(build('/admin/users/export').exportUrl).toBe('/admin/users/export');
    });

    it('takes a { url } object', () => {
        expect(build({ url: '/admin/users/export' }).exportUrl).toBe('/admin/users/export');
    });

    it('takes a route function and reads its url', () => {
        expect(build(() => ({ url: '/admin/users/export' })).exportUrl).toBe('/admin/users/export');
    });

    it('null and false leave export off', () => {
        expect(build(null).exportUrl).toBeNull();
        expect(build(false).exportUrl).toBeNull();
    });
});

describe('DB.column() — editable()', () => {
    const url = (row: { id: number }) => `/products/${row.id}`;
    const column = (key = 'price') => DB.column<{ id: number }>().key(key);

    it('carries the config through', () => {
        const col = column().editable({ type: 'number', url, props: { min: 0 } }).build();

        expect(col.editable).toMatchObject({ type: 'number', props: { min: 0 } });
        expect(col.editable?.url({ id: 4 })).toBe('/products/4');
    });

    it('resolves the source of a select: options, then definitionKey, then its own definition', () => {
        const options = [{ label: 'A', value: 'a' }];
        const own = () => column('status').tag('definition').tagKey('orderStatus');

        expect(own().editable({ type: 'select', url, options }).build().editable?.definitionKey).toBeUndefined();
        expect(own().editable({ type: 'select', url, definitionKey: 'other' }).build().editable?.definitionKey).toBe('other');
        // The order of the calls does not matter.
        expect(
            column('status').editable({ type: 'select', url }).tag('definition').tagKey('orderStatus').build().editable
                ?.definitionKey,
        ).toBe('orderStatus');
    });

    it('refuses a missing url, a select without a source and a dotted key', () => {
        expect(() => column().editable({ type: 'text' } as never).build()).toThrow('must have a url callback');
        expect(() => column().editable({ type: 'select', url }).build()).toThrow('must have options or a definitionKey');
        // tagKey of a value-mode tag names a row property, not a definition.
        expect(() => column().tag('value').tagKey('color').editable({ type: 'select', url }).build()).toThrow();
        expect(() => column('user.name').editable({ type: 'text', url }).build()).toThrow('cannot have a dot');
    });
});

describe('DB.table() — savedViews()', () => {
    const table = () => DB.table().route('/api/x');

    it('keeps the browser variants as they were', () => {
        expect(table().build()).not.toHaveProperty('viewsKey');
        expect(table().savedViews().build().savedViews).toBe(true);
        expect(table().savedViews(false).build().savedViews).toBe(false);
        expect(table().savedViews().build()).not.toHaveProperty('viewsKey');
    });

    it('takes a server key, and falls back to the browser without one', () => {
        expect(table().savedViews({ server: 'users' }).build()).toMatchObject({ savedViews: true, viewsKey: 'users' });

        const fallback = table().savedViews({ server: null }).build();
        expect(fallback.savedViews).toBe(true);
        expect(fallback).not.toHaveProperty('viewsKey');
    });
});
