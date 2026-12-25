<?php

namespace Lvntr\StarterKit\Console\Commands\Concerns\MakeDomain;

use Illuminate\Support\Facades\Lang;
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
            ->reject(fn (array $field): bool => $field['name'] === 'password')
            ->map(fn ($f) => match ($f['type']) {
                'translatable' => "    {$f['name']}: Record<string, string>;\n    {$f['name']}_current: string;",
                'media' => "    {$f['name']}?: number[];\n    {$f['name']}_media?: Array<{ id: number; name: string; url: string; size: number; mime_type: string }>;",
                default => "    {$f['name']}: {$this->fieldToTsType($f['type'])}".($this->isNullable($f) ? ' | null;' : ';'),
            })
            ->implode("\n");

        $stub = <<<TS
export interface {$this->dn} {
    id: {$this->idTsType()};
{$resourceFields}
    created_at: string;
    updated_at: string;
}

TS;

        $this->putFile($typePath, $stub);

        // Add re-export to index.ts
        $exportLine = "export type { {$this->dn} } from './{$this->dnSnake}';";

        if ($this->fileExists($indexPath)) {
            $indexContent = $this->readFile($indexPath);

            if (str_contains($indexContent, $exportLine)) {
                $this->skipFile($indexPath);
            } else {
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

                $this->writeFile($indexPath, implode("\n", $lines));
            }
        }

        $this->step("  ✓ Type definition: <info>resources/js/types/{$this->dnSnake}.ts</info>");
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
        $title = Str::headline($this->dnPlural);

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
        $this->step("  ✓ Vue (empty): <info>resources/js/pages/{$this->inertiaPagePath('Index.vue')}</info>");
    }

    private function createFullVuePages(string $baseDir): void
    {
        $v = $this->dnSnake;
        $rn = $this->dnPSnake;
        $title = Str::headline($this->dnPlural);
        $dn = $this->dn;
        $dnCamel = Str::camel($this->dn);
        $idType = $this->idTsType();
        $subtitle = $idType === 'string' ? "{$dnCamel}Id" : "String({$dnCamel}Id)";
        $idAttribute = Str::kebab($dnCamel).'-id';
        $routeImport = Str::camel($this->dnPSnake);
        $formComponent = "{$dn}Form";
        $formImportPath = "@/pages/{$this->inertiaPagePath("components/{$formComponent}.vue")}";
        $routeImportPath = "@/routes/{$rn}";
        $refreshKey = "{$rn}-table";
        $dtColumns = $this->buildDatatableColumns($dn);
        $formFields = $this->buildFormFields();
        $canImport = $canSetup = $exportable = '';

        if ($this->withExport) {
            $canImport = "\n    import { useCan } from '@/composables/useCan';";
            $canSetup = "\n    const { can } = useCan();";
            $exportable = "\n        .exportable(can('{$rn}.export') ? {$routeImport}.export.url() : null)";
        }

        // ── Index.vue ────────────────────────────────────────────────
        $this->putFile("{$baseDir}/Index.vue", <<<VUE
<script setup lang="ts">
    import { DB } from '@lvntr/components/DatatableBuilder/core';{$canImport}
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
{$canSetup}
    const { confirmDelete } = useConfirm();
    const dialog = useDialog();
    const bus = useRefreshBus();

    const REFRESH_KEY = '{$refreshKey}';

    function openCreateDialog() {
        dialog.open({$formComponent}, { inDialog: true }, trans('sk-button.create'), {
            refreshKey: REFRESH_KEY,
        });
    }

    function openEditDialog({$dnCamel}Id: {$idType}) {
        dialog.open({$formComponent}, { {$dnCamel}Id, inDialog: true }, trans('sk-button.edit'), {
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
        .sortable(true){$exportable}
        .addColumns(
{$dtColumns}
        )
        .addActions(
            DB.action<{$dn}>()
                .icon('pi pi-pencil')
                .severity('warn')
                .label('sk-button.edit')
                .handle(({$dnCamel}) => openEditDialog({$dnCamel}.id)),
        )
        .addMenuActions(
            DB.menuAction<{$dn}>()
                .label('sk-button.edit')
                .icon('pi pi-pencil')
                .handle(({$dnCamel}) => openEditDialog({$dnCamel}.id)),
            DB.menuAction<{$dn}>()
                .label('sk-button.edit_on_page')
                .icon('pi pi-external-link')
                .handle(({$dnCamel}) => router.visit({$routeImport}.edit.url({$dnCamel}))),
            DB.menuAction<{$dn}>()
                .label('sk-button.delete')
                .icon('pi pi-trash')
                .separator()
                .handle(({$dnCamel}) => deleteRecord({$dnCamel})),
        )
        .build();
</script>

<template>
  <AdminLayout title="{$title}">
    <template #page-actions>
      <Button
        :label="\$t('sk-button.create')"
        icon="pi pi-plus"
        @click="openCreateDialog"
      />
    </template>
    <SkDatatable
      :config="tableConfig"
      :refresh-key="REFRESH_KEY"
    />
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
  <AdminLayout
    title="{$title}"
    :back-url="true"
  >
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
        {$dnCamel}Id: {$idType};
    }

    defineProps<Props>();
</script>

<template>
  <AdminLayout
    title="{$title}"
    :subtitle="{$subtitle}"
    :back-url="true"
  >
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
        {$dnCamel}Id?: {$idType} | null;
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
  <SkForm
    ref="formRef"
    :config="formConfig"
    @success="emit('success')"
    @cancel="emit('cancel')"
  />
</template>

VUE);

        $this->step('  ✓ Vue (full): <info>Index, Create, Edit, '.$formComponent.'</info>');
    }

    /**
     * Generate DataTable column lines from fields.
     */
    private function buildDatatableColumns(string $dn): string
    {
        if (! $this->withVueFields || empty($this->fields)) {
            return "            DB.column<{$dn}>().label('sk-common.id').key('id'),";
        }

        $lines = [];

        foreach ($this->fields as $field) {
            $key = $field['name'];
            $type = $field['type'];

            // The Resource never sends a password, and a foreign key is a bare id.
            if ($type === 'media' || $key === 'password' || isset($this->foreignKeys[$key])) {
                continue;
            }

            if ($type === 'translatable') {
                $lines[] = "            DB.column<{$dn}>().key('{$key}_current').label('{$this->attributeLabel($key)}'),";

                continue;
            }

            $col = "            DB.column<{$dn}>().key('{$key}'){$this->labelCall($key)}";

            if ($type === 'boolean') {
                $col .= ".tag('definition').tagKey('yesNo')";
            }

            $lines[] = $col.',';
        }

        // Only media fields: the table would have no column at all.
        return $lines === [] ? "            DB.column<{$dn}>().label('sk-common.id').key('id')," : implode("\n", $lines);
    }

    /**
     * Generate FormBuilder field lines from fields.
     */
    private function buildFormFields(): string
    {
        $routes = Str::camel($this->dnPSnake);

        if (! $this->withVueFields || empty($this->fields)) {
            return '                // TODO: add form fields here';
        }

        $lines = [];

        foreach ($this->fields as $field) {
            $key = $field['name'];
            $type = $field['type'];
            $call = ".key('{$key}'){$this->labelCall($key)}".($this->isNullable($field) ? '.optional()' : '');

            if (isset($this->foreignKeys[$key])) {
                $source = "{$routes}.{$this->relatedResource($this->foreignKeys[$key])}.options.url()";
                $lines[] = "                FB.select(){$call}.remoteSearch({$source}),";

                continue;
            }

            if ($key === 'password' && $this->hasField('password')) {
                $lines[] = "                FB.password(){$call}.toggleMask().required(!isEdit.value).default(''),";
                $lines[] = "                FB.password().key('password_confirmation').toggleMask().required(!isEdit.value).default(''),";

                continue;
            }

            $line = match ($type) {
                'integer', 'bigInteger', 'unsignedBigInteger', 'float', 'decimal' => "                FB.inputNumber(){$call},",
                'boolean' => "                FB.toggleSwitch(){$call},",
                'text', 'longText', 'json' => "                FB.textarea(){$call},",
                'date' => "                FB.inputText(){$call}.inputType('date'),",
                'dateTime', 'timestamp' => "                FB.inputText(){$call}.inputType('datetime-local'),",
                'translatable' => "                FB.translatableText(){$call}.maxLength(255),",
                'media' => $this->mediaFormField($key),
                default => "                FB.inputText(){$call},",
            };

            $lines[] = $line;
        }

        return implode("\n", $lines);
    }

    /** A label for a field the kit has no translation of; without one the screen shows the raw key. */
    private function labelCall(string $key): string
    {
        return Lang::has("validation.attributes.{$key}") ? '' : ".label('{$this->attributeLabel($key)}')";
    }

    /** An upload field with the limits of the generated requests. */
    private function mediaFormField(string $key): string
    {
        $accept = collect(self::MEDIA_EXTENSIONS)->map(fn (string $extension) => ".{$extension}")->implode(',');
        $indent = str_repeat(' ', 20);

        return "                FB.fileUpload()\n"
            ."{$indent}.key('{$key}'){$this->labelCall($key)}\n"
            ."{$indent}.optional()\n"
            ."{$indent}.multiple()\n"
            ."{$indent}.accept('{$accept}')\n"
            ."{$indent}.maxFileSize(".self::MEDIA_MAX_KILOBYTES." * 1024)\n"
            ."{$indent}.fileLimit(".self::MEDIA_MAX_FILES.")\n"
            ."{$indent}.existingMediaKey('{$key}_media')\n"
            ."{$indent}.deferExistingRemoval(),";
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

    /** Same type as the route helpers Wayfinder generates for the key. */
    private function idTsType(): string
    {
        return $this->idType === 'id' ? 'number' : 'string';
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
