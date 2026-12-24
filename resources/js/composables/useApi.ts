// resources/js/composables/useApi.ts

/**
 * Lightweight composable for making API requests to the Laravel backend.
 *
 * Automatically sets Accept: application/json and X-Requested-With headers,
 * reads XSRF-TOKEN from cookies for CSRF protection, and unwraps the
 * ApiResponse JSON envelope.
 *
 * Usage:
 *   const api = useApi();
 *   const user = await api.get<User>('/admin/users/1/data');
 *   await api.post('/admin/users', { name: 'Ali', email: 'ali@test.com' });
 *   await api.put('/admin/users/1', { name: 'Veli' });
 *   await api.delete('/admin/users/1');
 */

import { trans } from 'laravel-vue-i18n';
import { useToast } from 'primevue/usetoast';
import { withBasePath } from './useBasePath';
import { getXsrfToken } from './useCsrf';

/** Standard API response envelope returned by ApiResponse / to_api() */
export interface ApiEnvelope<T = unknown> {
    success: boolean;
    status: number;
    message: string;
    data: T;
    errors?: Record<string, string[]>;
    meta?: Record<string, unknown>;
}

/** Error class carrying the full API envelope for downstream handling */
export class ApiError extends Error {
    constructor(
        public readonly status: number,
        public readonly body: ApiEnvelope,
    ) {
        super(body.message || `API error: ${status}`);
        this.name = 'ApiError';
    }
}

type HttpMethod = 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE';

async function request<T = unknown>(
    method: HttpMethod,
    url: string,
    payload?: unknown,
    rejectRedirects = false,
): Promise<T> {
    const headers: Record<string, string> = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
    };

    // CSRF token for mutating requests
    const xsrf = getXsrfToken();
    if (xsrf) {
        headers['X-XSRF-TOKEN'] = xsrf;
    }

    const options: RequestInit = { method, headers, credentials: 'same-origin' };

    if (payload !== undefined && method !== 'GET') {
        if (payload instanceof FormData) {
            // The browser sets the multipart Content-Type itself: only it knows the boundary.
            options.body = payload;
        } else {
            headers['Content-Type'] = 'application/json';
            options.body = JSON.stringify(payload);
        }
    }

    const response = await fetch(withBasePath(url), options);

    if (rejectRedirects && response.redirected) {
        throw new ApiError(response.status, {
            success: false,
            status: response.status,
            message: trans('sk-message.invalid_response'),
            data: null as unknown as T,
        });
    }

    // 204 No Content — return null
    if (response.status === 204) {
        return null as T;
    }

    let json: ApiEnvelope<T>;
    try {
        json = (await response.json()) as ApiEnvelope<T>;
    } catch {
        // Non-JSON response (HTML error page, empty body, proxy timeout, etc.)
        // Synthesize an envelope so the caller gets a consistent ApiError.
        throw new ApiError(response.status, {
            success: false,
            status: response.status,
            message: response.ok
                ? trans('sk-message.invalid_response')
                : trans('sk-message.request_failed', { status: String(response.status) }),
            data: null as unknown as T,
        });
    }

    if (!response.ok || !json.success) {
        throw new ApiError(response.status, json as ApiEnvelope);
    }

    return json.data;
}

export interface UseApiOptions {
    /** Show toast on error (default: true). Pass false to handle errors manually. */
    toast?: boolean;
    /**
     * Fail when the browser followed a redirect (default: false). The answer then comes from
     * another endpoint, so it says nothing about the request that was sent.
     */
    rejectRedirects?: boolean;
}

export function useApi(apiOptions: UseApiOptions = {}) {
    const showToast = apiOptions.toast !== false;
    const rejectRedirects = apiOptions.rejectRedirects === true;
    let toast: ReturnType<typeof useToast> | null = null;

    if (showToast) {
        try {
            toast = useToast();
        } catch {
            // Outside component context — toast unavailable
        }
    }

    async function withErrorHandling<T>(promise: Promise<T>): Promise<T> {
        try {
            return await promise;
        } catch (error) {
            if (toast) {
                const detail =
                    error instanceof ApiError
                        ? error.message
                        : error instanceof Error && error.message
                          ? error.message
                          : trans('sk-message.network_error');

                toast.add({
                    severity: 'error',
                    summary: trans('sk-message.error_summary'),
                    detail,
                    group: 'bc',
                    life: 5000,
                });
            }
            throw error;
        }
    }

    return {
        /** GET request — returns unwrapped data */
        get: <T = unknown>(url: string) => withErrorHandling(request<T>('GET', url, undefined, rejectRedirects)),

        /** POST request — returns unwrapped data */
        post: <T = unknown>(url: string, payload?: unknown) =>
            withErrorHandling(request<T>('POST', url, payload, rejectRedirects)),

        /** PUT request — returns unwrapped data */
        put: <T = unknown>(url: string, payload?: unknown) =>
            withErrorHandling(request<T>('PUT', url, payload, rejectRedirects)),

        /** PATCH request — returns unwrapped data */
        patch: <T = unknown>(url: string, payload?: unknown) =>
            withErrorHandling(request<T>('PATCH', url, payload, rejectRedirects)),

        /** DELETE request — returns unwrapped data */
        delete: <T = unknown>(url: string, payload?: unknown) =>
            withErrorHandling(request<T>('DELETE', url, payload, rejectRedirects)),
    };
}
