<script setup lang="ts">
    import { DB } from '@lvntr/components/DatatableBuilder/core';
    import AdminLayout from '@/layouts/AdminLayout.vue';
    import type { Product } from '@/types';
    import products from '@/routes/products';

    /**
     * Test page of datatable-editing.spec.ts: the generated products with a price that
     * is changed in the table. bootstrap-fixture-app.sh copies it into the fixture app
     * and adds the route that saves the price alone.
     */
    const tableConfig = DB.table<Product>()
        .route(products.dtApi.url())
        .sortable(true)
        .addColumns(
            DB.column<Product>().key('title_current').label('Title'),
            DB.column<Product>()
                .key('price')
                .label('Price')
                .editable({
                    type: 'number',
                    url: (product) => products.price.url(product),
                    props: { maxFractionDigits: 2 },
                }),
        )
        .build();
</script>

<template>
    <AdminLayout title="Product prices">
        <SkDatatable :config="tableConfig" />
    </AdminLayout>
</template>
