<?php

namespace Lvntr\StarterKit\Console\Commands\Concerns\MakeDomain;

use Illuminate\Support\Str;
use Lvntr\StarterKit\Console\Commands\MakeDomainCommand;

/**
 * The TypeScript type definition and the Vue pages.
 *
 * Part of {@see MakeDomainCommand}, split out by concern only: it reads and writes
 * that command's state and calls its other concerns.
 */
trait GeneratesFrontend
{
    private function createTypeDefinition(): void
    {
        $typePath = resource_path("js/types/{$this->dnSnake}.ts");
        $indexPath = resource_path('js/types/index.ts');

        $resourceFields = collect($this->fields)
            ->map(fn ($f) => "    {$f['name']}: {$this->fieldToTsType($f['type'])};")
            ->implode("\n");

        $stub = <<<TS
export interface {$this->dn} {
    id: string;
{$resourceFields}
    created_at: string;
    updated_at: string;
}

TS;

        $this->putFile($typePath, $stub);

        // Add re-export to index.ts
        $exportLine = "export type { {$this->dn} } from './{$this->dnSnake}';";

        if (file_exists($indexPath)) {
            $indexContent = file_get_contents($indexPath);

            if (! str_contains($indexContent, $exportLine)) {
                // Find the last export type line and add after it
                $lines = explode("\n", $indexContent);
                $lastExportIndex = -1;

                foreach ($lines as $i => $line) {
                    if (str_starts_with(trim($line), 'export type {')) {
                        $lastExportIndex = $i;
                    }
                }

                if ($lastExportIndex >= 0) {
                    array_splice($lines, $lastExportIndex + 1, 0, [$exportLine]);
                } else {
                    $lines[] = $exportLine;
                }

                file_put_contents($indexPath, implode("\n", $lines));
            }
        }

        $this->line("  ✓ Type definition: <info>resources/js/types/{$this->dnSnake}.ts</info>");
    }

    private function createVuePages(): void
    {
        $baseDir = resource_path("js/pages/{$this->inertiaPagePath('')}");

        if ($this->vueMode === 'empty') {
            $this->createEmptyVuePage($baseDir);

            return;
        }

        $this->createFullVuePages($baseDir);
    }

    private function createEmptyVuePage(string $baseDir): void
    {
        $pagePath = "{$baseDir}/Index.vue";
        $title = $this->dnPSnake;

        $stub = <<<VUE
<script setup lang="ts">
    import AdminLayout from '@/layouts/AdminLayout.vue';
</script>

<template>
    <AdminLayout title="{$title}">
        <div />
    </AdminLayout>
</template>

VUE;

        $this->putFile($pagePath, $stub);
        $this->line("  ✓ Vue (empty): <info>resources/js/pages/{$this->inertiaPagePath('Index.vue')}</info>");
    }

    private function createFullVuePages(string $baseDir): void
    {
        $v = $this->dnSnake;
        $rn = $this->dnPSnake;
        $dn = $this->dn;
        $dnCamel = Str::camel($this->dn);
        $idAttribute = Str::kebab($dnCamel).'-id';
        $routeImport = Str::camel($this->dnPSnake);
        $formComponent = "{$dn}Form";
        $formImportPath = "@/pages/{$this->inertiaPagePath("components/{$formComponent}.vue")}";
        $routeImportPath = "@/routes/{$rn}";
        $refreshKey = "{$rn}-table";
        $dtColumns = $this->buildDatatableColumns($dn);
        $formFields = $this->buildFormFields();

        // ── Index.vue ────────────────────────────────────────────────
        $this->putFile("{$baseDir}/Index.vue", <<<VUE
<script setup lang="ts">
    import { DB } from '@lvntr/components/DatatableBuilder/core';
    import { useConfirm } from '@/composables/useConfirm';
    import { useDialog } from '@/composables/useDialog';
    import { useRefreshBus } from '@/composables/useRefreshBus';
    import AdminLayout from '@/layouts/AdminLayout.vue';
    import type { {$dn} } from '@/types';
    import { router } from '@inertiajs/vue3';
    import { trans } from 'laravel-vue-i18n';

    import {$formComponent} from '{$formImportPath}';
    import {$routeImport} from '{$routeImportPath}';
    import { Button } from 'primevue';

    const { confirmDelete } = useConfirm();
    const dialog = useDialog();
    const bus = useRefreshBus();

    const REFRESH_KEY = '{$refreshKey}';

    function openCreateDialog() {
        dialog.open({$formComponent}, { inDialog: true }, trans('{$rn}.create'), {
            refreshKey: REFRESH_KEY,
        });
    }

    function openEditDialog({$dnCamel}Id: string) {
        dialog.open({$formComponent}, { {$dnCamel}Id, inDialog: true }, trans('{$rn}.edit'), {
            refreshKey: REFRESH_KEY,
        });
    }

    function deleteRecord({$dnCamel}: {$dn}) {
        confirmDelete(
            () => {
                router.delete({$routeImport}.destroy.url({$dnCamel}), {
                    onSuccess: () => bus.refresh(REFRESH_KEY),
                });
            },
        );
    }

    const tableConfig = DB.table<{$dn}>()
        .route({$routeImport}.dtApi.url())
        .sortable(true)
        .addColumns(
{$dtColumns}
        )
        .addActions(
            DB.action<{$dn}>()
                .icon('pi pi-pencil')
                .severity('warn')
                .label('button.edit')
                .handle(({$dnCamel}) => openEditDialog({$dnCamel}.id)),
        )
        .addMenuActions(
            DB.menuAction<{$dn}>()
                .label('button.edit')
                .icon('pi pi-pencil')
                .handle(({$dnCamel}) => openEditDialog({$dnCamel}.id)),
            DB.menuAction<{$dn}>()
                .label('button.edit_on_page')
                .icon('pi pi-external-link')
                .handle(({$dnCamel}) => router.visit({$routeImport}.edit.url({$dnCamel}))),
            DB.menuAction<{$dn}>()
                .label('button.delete')
                .icon('pi pi-trash')
                .separator()
                .handle(({$dnCamel}) => deleteRecord({$dnCamel})),
        )
        .build();
</script>

<template>
    <AdminLayout title="{$rn}">
        <template #page-actions>
            <Button label="Ekle" icon="pi pi-plus" @click="openCreateDialog" />
        </template>
        <SkDatatable :config="tableConfig" :refresh-key="REFRESH_KEY" />
    </AdminLayout>
</template>

VUE);

        // ── Create.vue ───────────────────────────────────────────────
        $this->putFile("{$baseDir}/Create.vue", <<<VUE
<script setup lang="ts">
    import AdminLayout from '@/layouts/AdminLayout.vue';
    import {$formComponent} from '{$formImportPath}';
</script>

<template>
    <AdminLayout title="{$rn}" :back-url="true">
        <{$formComponent} />
    </AdminLayout>
</template>

VUE);

        // ── Edit.vue ─────────────────────────────────────────────────
        $this->putFile("{$baseDir}/Edit.vue", <<<VUE
<script setup lang="ts">
    import AdminLayout from '@/layouts/AdminLayout.vue';
    import {$formComponent} from '{$formImportPath}';

    interface Props {
        {$dnCamel}Id: string;
    }

    defineProps<Props>();
</script>

<template>
    <AdminLayout title="{$rn}" :subtitle="{$dnCamel}Id" :back-url="true">
        <{$formComponent} :{$idAttribute}="{$dnCamel}Id" />
    </AdminLayout>
</template>

VUE);

        // ── components/Form.vue ──────────────────────────────────────
        $this->putFile("{$baseDir}/components/{$formComponent}.vue", <<<VUE
<script setup lang="ts">
    import { FB } from '@lvntr/components/FormBuilder/core';
    import SkForm from '@lvntr/components/FormBuilder/SkForm.vue';
    import {$routeImport} from '{$routeImportPath}';

    interface Props {
        {$dnCamel}Id?: string | null;
        inDialog?: boolean;
    }

    const props = withDefaults(defineProps<Props>(), {
        {$dnCamel}Id: null,
        inDialog: false,
    });

    const emit = defineEmits<{
        success: [];
        cancel: [];
    }>();

    const formRef = ref<InstanceType<typeof SkForm>>();
    const isEdit = computed(() => !!props.{$dnCamel}Id);

    const formConfig = computed(() => {
        const builder = FB.form()
            .layout('vertical')
            .cols(2)
            .submit({
                url: isEdit.value ? {$routeImport}.update.url(props.{$dnCamel}Id!) : {$routeImport}.store.url(),
                method: isEdit.value ? 'put' : 'post',
            })
            .inDialog(props.inDialog)
            .actionsPosition('bottom');

        if (isEdit.value) {
            builder.dataUrl({$routeImport}.data.url(props.{$dnCamel}Id!)).dataKey('{$v}');
        }

        return builder
            .addFields(
{$formFields}
            )
            .build();
    });

    defineExpose({ reset: () => formRef.value?.reset() });
</script>

<template>
    <SkForm ref="formRef" :config="formConfig" @success="emit('success')" @cancel="emit('cancel')" />
</template>

VUE);

        $this->line('  ✓ Vue (full): <info>Index, Create, Edit, '.$formComponent.'</info>');
    }

    /**
     * Generate DataTable column lines from fields.
     */
    private function buildDatatableColumns(string $dn): string
    {
        if (! $this->withVueFields || empty($this->fields)) {
            return "            DB.column<{$dn}>().label('common.id').key('id'),";
        }

        $lines = [];

        foreach ($this->fields as $field) {
            $key = $field['name'];
            $type = $field['type'];

            $col = "            DB.column<{$dn}>().key('{$key}')";

            if ($type === 'boolean') {
                $col .= ".tag('definition')";
            }

            $lines[] = $col.',';
        }

        return implode("\n", $lines);
    }

    /**
     * Generate FormBuilder field lines from fields.
     */
    private function buildFormFields(): string
    {
        if (! $this->withVueFields || empty($this->fields)) {
            return '                // TODO: add form fields here';
        }

        $lines = [];

        foreach ($this->fields as $field) {
            $key = $field['name'];
            $type = $field['type'];

            $line = match ($type) {
                'integer', 'bigInteger', 'unsignedBigInteger', 'float', 'decimal' => "                FB.inputNumber().key('{$key}'),",
                'boolean' => "                FB.toggleSwitch().key('{$key}'),",
                'text', 'longText' => "                FB.textarea().key('{$key}'),",
                'date' => "                FB.inputText().key('{$key}').inputType('date'),",
                'dateTime', 'timestamp' => "                FB.inputText().key('{$key}').inputType('datetime-local'),",
                default => "                FB.inputText().key('{$key}'),",
            };

            $lines[] = $line;
        }

        return implode("\n", $lines);
    }

    /**
     * Generate TypeScript type for a field.
     */
    private function fieldToTsType(string $type): string
    {
        return match ($type) {
            'integer', 'bigInteger', 'unsignedBigInteger', 'float', 'decimal' => 'number',
            'boolean' => 'boolean',
            default => 'string',
        };
    }

    private function inertiaPagePath(string $page): string
    {
        $segments = array_merge(
            ['Admin'],
            array_slice($this->domainSegments, 0, -1),
            [$this->dnPlural, $page]
        );

        return implode('/', $segments);
    }
}
