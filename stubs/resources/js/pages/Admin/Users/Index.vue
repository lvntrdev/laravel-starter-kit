<script setup lang="ts">
    import { withBasePath } from '@/composables/useBasePath';
    import { useCan } from '@/composables/useCan';
    import { useConfirm } from '@/composables/useConfirm';
    import { useDialog } from '@/composables/useDialog';
    import { useRefreshBus } from '@/composables/useRefreshBus';
    import { useDatatableSelection } from '@/composables/useDatatableSelection';
    import AdminLayout from '@/layouts/AdminLayout.vue';
    import type { User } from '@/types';
    import { router, usePage } from '@inertiajs/vue3';
    import { DB } from '@lvntr/components/DatatableBuilder/core';
    import { formatDate } from '@lvntr/components/utils/datetime';
    import { trans } from 'laravel-vue-i18n';

    import UserForm from '@/pages/Admin/Users/components/UserForm.vue';
    import users from '@/routes/users';
    import { Button } from 'primevue';

    interface Props {
        /** Roles the user may assign. */
        roleOptions: { label: string; value: string; color: string | null }[];
        /** Roles that can appear in the list. */
        roleFilterOptions?: { label: string; value: string; color: string | null }[];
        timezones: string[];
    }

    const props = defineProps<Props>();

    // An older UserController does not send the wider list.
    const listedRoles = props.roleFilterOptions ?? props.roleOptions;

    const { confirmDelete, confirmAction } = useConfirm();
    const dialog = useDialog();
    const bus = useRefreshBus();
    const { can } = useCan();

    const REFRESH_KEY = 'users-table';

    // ── Bulk Selection ─────────────────────────────────────────────────────────────

    const selection = useDatatableSelection({
        bulkUrl: users.bulk.url(),
        idKey: 'id',
        onSuccess: () => bus.refresh(REFRESH_KEY),
    });

    // ── Create dialog ─────────────────────────────────────────────────────────────

    function openCreateDialog() {
        dialog.open(
            UserForm,
            { inDialog: true, roleOptions: props.roleOptions, timezones: props.timezones },
            trans('sk-user.create'),
            {
                icon: 'pi pi-user-plus',
                subtitle: trans('sk-user.create_subtitle'),
                refreshKey: REFRESH_KEY,
            },
        );
    }

    // ── Edit dialog ───────────────────────────────────────────────────────────────

    function openEditDialog(userId: string) {
        dialog.open(
            UserForm,
            { userId, inDialog: true, roleOptions: props.roleOptions, timezones: props.timezones },
            trans('sk-user.edit'),
            {
                icon: 'pi pi-user-edit',
                subtitle: trans('sk-user.edit_subtitle'),
                refreshKey: REFRESH_KEY,
            },
        );
    }

    // ── Delete ────────────────────────────────────────────────────────────────────

    function deleteUser(user: User) {
        confirmDelete(
            () => {
                router.delete(users.destroy.url(user), {
                    onSuccess: () => bus.refresh('users-table'),
                });
            },
            trans('sk-user.delete_confirm', { name: user.full_name }),
        );
    }

    // ── Sign in as user (impersonation) ───────────────────────────────────────────

    // Read defensively: the Wayfinder module exists only once routes were regenerated
    // after the update; until then fall back to the vendor path (src/routes/impersonation.php).
    const impersonationRoutes = import.meta.glob<{ start?: { url: (user: string) => string } }>(
        '../../../routes/impersonation{.ts,/index.ts}',
        { eager: true },
    );
    const impersonationStart = Object.values(impersonationRoutes)[0]?.start;

    function impersonationStartUrl(userId: string): string {
        return impersonationStart ? impersonationStart.url(userId) : withBasePath(`/impersonation/${encodeURIComponent(userId)}`);
    }

    const page = usePage();

    // Cosmetic only: StartImpersonationAction re-checks every rule on the server.
    const canImpersonate = computed(() => {
        const state = page.props.impersonation as { can_start?: boolean; active?: boolean } | undefined;
        return state?.can_start === true && state.active !== true;
    });
    const authUserId = computed(() => String(page.props.auth?.user?.id ?? ''));

    function impersonate(user: User) {
        confirmAction({
            header: trans('sk-impersonation.start'),
            message: trans('sk-impersonation.confirm'),
            icon: 'pi pi-user',
            acceptLabel: trans('sk-impersonation.start'),
            onAccept: () => router.post(impersonationStartUrl(String(user.id))),
        });
    }

    // ── Bulk Delete ───────────────────────────────────────────────────────────────

    /** Filter snapshot — reflects the table's active filters for cross-page selection. */
    const activeFilterSnapshot = ref<Record<string, unknown>>({});

    function confirmBulkDelete(totalFiltered: number) {
        if (!selection.hasSelection.value) return;

        const isAllMode = selection.isAllFilteredMode.value;
        const count = selection.selectedCount.value;

        const message = isAllMode
            ? trans('sk-datatable.bulk_delete_confirm_all', { total: String(totalFiltered) })
            : trans('sk-datatable.bulk_delete_confirm', { count: String(count) });

        confirmAction({
            header: trans('sk-datatable.bulk_delete_header'),
            message,
            icon: 'pi pi-trash',
            acceptLabel: trans('sk-button.delete'),
            acceptClass: 'p-button-danger',
            onAccept: () => {
                selection.executeBulkAction('delete', activeFilterSnapshot.value);
            },
        });
    }

    // ── SkDatatable ─────────────────────────────────────────────────────────────────

    // Read defensively: a customised routes/web/user-route.php skipped by sk:update leaves Wayfinder without users.export.
    const exportRoute = (users as unknown as Record<string, { url: () => string } | undefined>).export;

    const tableConfig = DB.table<User>()
        .route(users.dtApi.url())
        // .searchable(true)
        .sortable(true)
        .savedViews({ server: 'users' })
        .exportable(can('users.export') && exportRoute ? exportRoute.url() : null, { queue: 'users' })
        .importable(can('users.import') && can('users.create') ? 'users' : null)
        // .isCard(false)
        // .pagination(true)
        .addColumns(
            DB.column<User>().label('sk-common.full_name').key('full_name'),
            DB.column<User>().key('email'),
            DB.column<User>()
                .label('sk-common.role')
                .key('role')
                .tag('value')
                .tagLabels(Object.fromEntries(listedRoles.map((o) => [o.value, o.label])))
                .tagSeverityKey('role_color')
                .tagSoft(),
            DB.column<User>().key('status').tag('definition').tagKey('userStatus').tagOutlined(),
            DB.column<User>()
                .label('sk-common.created_at')
                .key('created_at')
                .render((row, escape) => escape(formatDate(row.created_at))),
        )
        .addFilters(
            // inline() → header'da pill olarak; aynı filtreler filtre popover'ında da listelenir
            DB.filter().key('status').definitionOptions('userStatus').inline(),
            DB.filter().key('role').label('sk-common.role').type('select').options(listedRoles).inline(),
            // Tarih aralığı filtresi — hem header'da (inline) hem filtre popover'ında (created_at_from / _to)
            DB.filter().key('created_at').label('sk-common.created_at').type('daterange').inline(),
        )
        .addActions(
            DB.action<User>()
                .icon('pi pi-pencil')
                .severity('warn')
                .label('sk-button.edit')
                .visible((user) => can('users.update') && user.can_update !== false)
                .handle((user) => openEditDialog(user.id)),
            DB.action<User>()
                .icon('pi pi-user')
                .severity('info')
                .label('sk-impersonation.start')
                .visible((user) => canImpersonate.value && String(user.id) !== authUserId.value)
                .handle((user) => impersonate(user)),
            DB.action<User>()
                .icon('pi pi-trash')
                .severity('danger')
                .label('sk-button.delete')
                .visible((user) => can('users.delete') && user.can_delete !== false)
                .handle((user) => deleteUser(user)),
        )
        .build();

    // ── Table ref for total count access ──────────────────────────────────────────
    const tableRef = ref();
    const totalFiltered = ref(0);

    function onTableLoad(_data: unknown[], total: number) {
        // total = meta.total from the API response (all filtered records, not just current page).
        totalFiltered.value = total;

        // Update filter snapshot from the table's current URL params.
        // SkDatatable syncs state to URL on every load, so we parse it here.
        const params = new URLSearchParams(window.location.search);
        const snapshot: Record<string, unknown> = {};
        params.forEach((val, key) => {
            snapshot[key] = val;
        });
        activeFilterSnapshot.value = snapshot;
    }
</script>

<template>
  <AdminLayout
    :title="$t('sk-menu.users')"
    :subtitle="$t('sk-user.subtitle')"
  >
    <template
      v-if="can('users.create')"
      #page-actions
    >
      <Button
        :label="$t('sk-user.create')"
        icon="pi pi-user-plus"
        @click="openCreateDialog"
      />
    </template>

    <SkDatatable
      ref="tableRef"
      :config="tableConfig"
      :refresh-key="REFRESH_KEY"
      :selection="selection"
      @load="onTableLoad"
    >
      <!-- Floating bulk bar actions — the bar (count label + clear) is built into SkDatatable -->
      <template #bulk-actions>
        <!-- Select all filtered (cross-page) -->
        <Button
          v-if="!selection.isAllFilteredMode.value && totalFiltered > selection.selectedCount.value"
          :label="$t('sk-datatable.bulk_select_all_filtered', { total: String(totalFiltered) })"
          size="small"
          severity="secondary"
          variant="text"
          @click="selection.selectAllFiltered()"
        />

        <!-- Bulk delete -->
        <Button
          v-if="can('users.delete')"
          :label="$t('sk-datatable.bulk_delete')"
          icon="pi pi-trash"
          size="small"
          severity="danger"
          variant="text"
          :loading="selection.submitting.value"
          @click="confirmBulkDelete(totalFiltered)"
        />
      </template>
    </SkDatatable>
  </AdminLayout>
</template>
