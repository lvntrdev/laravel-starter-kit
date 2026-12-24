// Lvntr Starter Kit - Vue Component Exports
// Import components from this package:
//   import { SkForm, SkDatatable, SkTabs } from '@lvntr/starter-kit'
//   import SkForm from '@lvntr/starter-kit/FormBuilder'

// FormBuilder
export { default as SkForm } from './FormBuilder/SkForm.vue';
export { default as SkFormInput } from './FormBuilder/SkFormInput.vue';
export { default as SkColorSelector } from './FormBuilder/SkColorSelector.vue';
export * from './FormBuilder/core';

// FormBuilder inputs (sub-components)
export { default as EditorInput } from './FormBuilder/inputs/EditorInput.vue';
export { default as FileManagerPicker } from './FileManager/components/FileManagerPicker.vue';
/** @deprecated Use `FileManagerPicker`. */
export { default as EditorImagePicker } from './FormBuilder/inputs/EditorImagePicker.vue';
export { default as EditorColorPalette } from './FormBuilder/inputs/EditorColorPalette.vue';
export { default as TranslatableInput } from './FormBuilder/inputs/TranslatableInput.vue';

// DatatableBuilder
export { default as SkDatatable } from './DatatableBuilder/SkDatatable.vue';
export * from './DatatableBuilder/core';

// TabBuilder
export { default as SkTabs } from './TabBuilder/SkTabs.vue';
export * from './TabBuilder/core';

// Skeleton
export { default as PageLoading } from './Skeleton/PageLoading.vue';
export { default as SkeletonBox } from './Skeleton/SkeletonBox.vue';
export { default as SkeletonCard } from './Skeleton/SkeletonCard.vue';
export { default as SkeletonTable } from './Skeleton/SkeletonTable.vue';
export { default as SkeletonText } from './Skeleton/SkeletonText.vue';

// UI
export { default as ToastComponent } from './ui/ToastComponent.vue';
export { default as AppDialog } from './ui/AppDialog.vue';
export { default as AvatarUpload } from './ui/AvatarUpload.vue';
export { default as SkImageUpload } from './ui/SkImageUpload.vue';
export { default as ConfirmDialogComponent } from './ui/ConfirmDialogComponent.vue';
export { default as ImageLightbox } from './ui/ImageLightbox.vue';
export { default as FilePreviewModal } from './ui/FilePreviewModal.vue';
export { default as ToggleFeatureCard } from './ui/ToggleFeatureCard.vue';
export { default as MimePickerField } from './ui/MimePickerField.vue';
export { default as SkCard } from './ui/SkCard.vue';
export { default as SkPageLoader } from './ui/SkPageLoader.vue';
export { default as SkRemoteSelect } from './ui/SkRemoteSelect.vue';
export { default as TurnstileWidget } from './ui/TurnstileWidget.vue';
export { default as SkNotificationBell } from './ui/SkNotificationBell.vue';
export { default as SkNotificationPreferences } from './ui/SkNotificationPreferences.vue';
export { default as SkSocialLogin } from './ui/SkSocialLogin.vue';
export { default as SkSocialAccounts } from './ui/SkSocialAccounts.vue';
export { default as SkCommandPalette } from './ui/SkCommandPalette.vue';
export { default as SkImpersonationBanner } from './ui/SkImpersonationBanner.vue';
export { default as SkSystemBanner } from './ui/SkSystemBanner.vue';

// Dashboard widgets
export { default as SkStatCard } from './ui/widgets/SkStatCard.vue';
export { default as SkSparkline } from './ui/widgets/SkSparkline.vue';
export { default as SkLineChart } from './ui/widgets/SkLineChart.vue';
export { default as SkDonutChart } from './ui/widgets/SkDonutChart.vue';
export { default as SkActivityList } from './ui/widgets/SkActivityList.vue';
export type {
    SkActivityItem,
    SkDonutSegment,
    SkLineSeries,
    SkTrend,
    SkWidgetColor,
} from './ui/widgets/widgets';

// FileManager
export { default as FileManager } from './FileManager/FileManager.vue';
export * from './FileManager';

// Utilities
export * from './utils/datetime';
