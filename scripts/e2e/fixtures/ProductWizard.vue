<script setup lang="ts">
    import { FB } from '@lvntr/components/FormBuilder/core';
    import SkForm from '@lvntr/components/FormBuilder/SkForm.vue';
    import AdminLayout from '@/layouts/AdminLayout.vue';
    import products from '@/routes/products';

    /**
     * Test page of form-wizard.spec.ts: the generated Product form split into three
     * steps. bootstrap-fixture-app.sh copies it into the fixture app; it saves
     * through the module's own store and update routes.
     */
    interface Props {
        productId?: number | null;
    }

    const props = withDefaults(defineProps<Props>(), { productId: null });

    const formRef = ref<InstanceType<typeof SkForm>>();

    const formConfig = computed(() => {
        const id = props.productId;

        return FB.wizard()
            .layout('vertical')
            .cols(2)
            .resource({
                store: products.store.url(),
                update: id ? products.update.url(id) : '',
                data: id ? products.data.url(id) : '',
                key: 'product',
                id,
            })
            .addSteps(
                FB.step('General')
                    .key('general')
                    .subtitle('The name customers see.')
                    .addFields(FB.translatableText().key('title').label('Title').maxLength(255)),
                FB.step('Price').key('price').addFields(FB.inputNumber().key('price').label('Price')),
                FB.step('Files')
                    .key('files')
                    .addFields(
                        FB.fileUpload()
                            .key('gallery')
                            .label('Gallery')
                            .optional()
                            .multiple()
                            .accept('.jpg,.jpeg,.png,.webp,.pdf')
                            .existingMediaKey('gallery_media')
                            .deferExistingRemoval(),
                    ),
            )
            .build();
    });
</script>

<template>
    <AdminLayout title="Product wizard">
        <SkForm ref="formRef" :config="formConfig" @success="formRef?.reset()" />
    </AdminLayout>
</template>
