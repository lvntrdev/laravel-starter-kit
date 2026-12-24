// resources/js/pages/Admin/Settings/components/webhooks.ts
import type { TagColor } from '@lvntr/components/DatatableBuilder/core/types';

/** Vendor route (src/routes/webhooks.php); a vendor page cannot rely on the app's generated routes. */
export const WEBHOOKS_URL = '/settings/webhooks';

export interface WebhookEndpoint {
    id: number;
    name: string;
    url: string;
    events: string[];
    is_active: boolean;
    created_at: string;
}

export interface WebhookEvent {
    key: string;
    label: string;
}

export interface WebhookFormData {
    endpoint: WebhookEndpoint | null;
    events: WebhookEvent[];
    queue_is_sync: boolean;
}

export type WebhookDeliveryStatus = 'pending' | 'succeeded' | 'failed';

export interface WebhookDelivery {
    id: number;
    uuid: string;
    endpoint_id: number;
    endpoint_name: string;
    event: string;
    status: WebhookDeliveryStatus;
    attempts: number;
    response_status: number | null;
    duration_ms: number | null;
    error: string | null;
    last_attempt_at: string | null;
    next_attempt_at: string | null;
    created_at: string;
    can_retry: boolean;
}

export interface WebhookDeliveryWithBodies extends WebhookDelivery {
    /** The JSON text that was sent. */
    payload: string;
    response_excerpt: string | null;
}

export const STATUS_LABELS: Record<WebhookDeliveryStatus, string> = {
    pending: 'sk-webhooks.statuses.pending',
    succeeded: 'sk-webhooks.statuses.succeeded',
    failed: 'sk-webhooks.statuses.failed',
};

export const STATUS_COLORS: Record<WebhookDeliveryStatus, TagColor> = {
    pending: 'amber',
    succeeded: 'emerald',
    failed: 'red',
};

export const STATUS_ICONS: Record<WebhookDeliveryStatus, string> = {
    pending: 'pi pi-clock',
    succeeded: 'pi pi-check',
    failed: 'pi pi-times',
};
