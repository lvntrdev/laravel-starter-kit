import { describe, expect, it } from 'vitest';
import { FB, StepBuilder, WizardBuilder } from '../core';

const submit = { url: '/items', method: 'post' as const };

function twoSteps() {
    return [
        FB.step('steps.general').addFields(FB.inputText().key('name'), FB.inputText().key('email')),
        FB.step('steps.price').addFields(FB.inputNumber().key('price')),
    ];
}

describe('FB.wizard()', () => {
    it('keeps every field in `fields`, in step order, and lists them per step', () => {
        const config = FB.wizard().submit(submit).addSteps(...twoSteps()).build();

        expect(config.fields.map((f) => f.key)).toEqual(['name', 'email', 'price']);
        expect(config.steps?.map((s) => s.fieldKeys)).toEqual([['name', 'email'], ['price']]);
        expect(config.validateSteps).toBe(true);
    });

    it('carries key, title and subtitle of a step', () => {
        const config = FB.wizard()
            .submit(submit)
            .addSteps(FB.step().key('general').title('t').subtitle('s').addFields(FB.inputText().key('name')))
            .build();

        expect(config.steps).toEqual([{ key: 'general', title: 't', subtitle: 's', fieldKeys: ['name'] }]);
    });

    it('names a step without a key by its place, the same on every rebuild', () => {
        const build = () => FB.wizard().submit(submit).addSteps(...twoSteps()).build();

        expect(build().steps?.map((s) => s.key)).toEqual(['__step_1', '__step_2']);
        expect(build().steps?.map((s) => s.key)).toEqual(['__step_1', '__step_2']);
    });

    it('takes the FB.form() options and resource()', () => {
        const wizard = FB.wizard()
            .cols(12)
            .permission('items.update')
            .resource({ store: '/items', update: '/items/7', data: '/items/7/data', key: 'item', id: 7 })
            .addSteps(...twoSteps())
            .validateSteps(false);
        const config = wizard.build();

        expect(wizard).toBeInstanceOf(WizardBuilder);
        expect(FB.step()).toBeInstanceOf(StepBuilder);
        expect(config).toMatchObject({
            cols: 12,
            permission: 'items.update',
            submit: { url: '/items/7', method: 'put' },
            dataUrl: '/items/7/data',
            validateSteps: false,
        });
        // A second build() must not add the fields again.
        expect(wizard.build().fields).toHaveLength(3);
    });

    it('rejects a form that could not work', () => {
        expect(() => FB.wizard().submit(submit).build()).toThrow('at least one step');
        expect(() => FB.wizard().addSteps(...twoSteps()).build()).toThrow('submit() or resource()');
        expect(() => FB.wizard().addFields(FB.inputText().key('name'))).toThrow('FB.step()');
    });

    it('rejects a field key used twice, also inside a section', () => {
        const wizard = FB.wizard()
            .submit(submit)
            .addSteps(
                FB.step().addFields(FB.inputText().key('name')),
                FB.step().addFields(FB.section('More').addFields(FB.inputText().key('name'))),
            );

        expect(() => wizard.build()).toThrow('field key "name"');
    });

    it('rejects a step key used twice', () => {
        const wizard = FB.wizard()
            .submit(submit)
            .addSteps(
                FB.step().key('a').addFields(FB.inputText().key('name')),
                FB.step().key('a').addFields(FB.inputText().key('email')),
            );

        expect(() => wizard.build()).toThrow('step key "a"');
    });

    it('leaves a plain form without step settings', () => {
        const config = FB.form().submit(submit).addFields(FB.inputText().key('name')).build();

        expect(config).not.toHaveProperty('steps');
        expect(config).not.toHaveProperty('validateSteps');
    });
});
