import { afterEach, describe, it, expect, vi } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import { defineComponent, h } from 'vue';
import PrimeVue from 'primevue/config';
import EditorInput from '../inputs/EditorInput.vue';

vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: vi.fn() }) }));
const { basePath } = vi.hoisted(() => ({ basePath: { value: '' } }));
vi.mock('@/composables/useBasePath', () => ({ withBasePath: (p: string) => `${basePath.value}${p}` }));

/**
 * The file button opens the File Manager picker for ANY file type and links
 * the pick: a public file by its permanent URL, a private one by the
 * authorized download route — never the short-lived `url`.
 */
const DialogStub = defineComponent({
    name: 'DialogStub',
    setup(_props, { slots }) {
        return () => h('div', slots.default?.());
    },
});

function mountEditor() {
    return mount(EditorInput, {
        props: {
            modelValue: '<p>start</p>',
            toolbar: 'standard',
            imageUpload: { context: 'user', contextId: 7 },
        },
        global: {
            plugins: [PrimeVue],
            mocks: { $t: (key: string) => key },
            stubs: { Dialog: DialogStub, FileManagerPicker: true },
        },
    });
}

function file(publicUrl: string | null) {
    return {
        id: 5,
        uuid: null,
        name: 'report',
        file_name: 'report.pdf',
        mime_type: 'application/pdf',
        size: 10,
        folder_id: null,
        url: 'https://bucket.example/signed?expires=1',
        public_url: publicUrl,
        created_at: null,
    };
}

async function pickFile(wrapper: ReturnType<typeof mountEditor>, picked: ReturnType<typeof file>): Promise<string> {
    await flushPromises();
    await wrapper.get('[aria-label="sk-editor.file"]').trigger('click');
    const picker = wrapper.findComponent({ name: 'FileManagerPicker' });
    expect(picker.props('acceptedMimes')).toBeUndefined();
    (picker.props('onPick') as (f: typeof picked) => void)(picked);
    const events = wrapper.emitted('update:modelValue') ?? [];
    return events[events.length - 1]?.[0] as string;
}

describe('EditorInput file links', () => {
    it('links a private file through the authorized download route', async () => {
        const out = await pickFile(mountEditor(), file(null));

        expect(out).toContain('href="/file-manager/files/5/download?context=user&amp;context_id=7"');
        expect(out).toContain('>report.pdf</a>');
        expect(out).not.toContain('bucket.example');
    });

    it('links a public file by its permanent URL', async () => {
        const out = await pickFile(mountEditor(), file('https://cdn.example/report.pdf'));

        expect(out).toContain('href="https://cdn.example/report.pdf"');
    });
});

function image(embedUrl: string | null) {
    return {
        ...file('https://cdn.example/photo.png'),
        name: 'photo',
        file_name: 'photo.png',
        mime_type: 'image/png',
        embed_url: embedUrl,
    };
}

async function pickImage(wrapper: ReturnType<typeof mountEditor>, picked: ReturnType<typeof image>): Promise<string> {
    await flushPromises();
    await wrapper.get('[aria-label="sk-editor.image"]').trigger('click');
    const picker = wrapper.findComponent({ name: 'FileManagerPicker' });
    (picker.props('onPick') as (f: typeof picked) => void)(picked);
    const events = wrapper.emitted('update:modelValue') ?? [];
    return events[events.length - 1]?.[0] as string;
}

describe('EditorInput image sources', () => {
    const embed = '/file-manager/embed/9f1c2a34-5b6d-4e7f-8a90-1b2c3d4e5f60';

    afterEach(() => {
        basePath.value = '';
    });

    it('stores the permanent embed address over the public URL', async () => {
        const out = await pickImage(mountEditor(), image(embed));

        expect(out).toContain(`src="${embed}"`);
        expect(out).not.toContain('cdn.example');
    });

    it('prefixes the embed address with the app base path', async () => {
        basePath.value = '/panel';

        const out = await pickImage(mountEditor(), image(embed));

        expect(out).toContain(`src="/panel${embed}"`);
    });

    it('falls back to the public URL when the file has no embed address', async () => {
        const out = await pickImage(mountEditor(), image(null));

        expect(out).toContain('src="https://cdn.example/photo.png"');
        expect(out).not.toContain('bucket.example');
    });
});
