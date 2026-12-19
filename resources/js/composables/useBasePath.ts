// resources/js/composables/useBasePath.ts

import { usePage } from '@inertiajs/vue3';

/**
 * Prefix a root-relative app path with the sub-path the app is deployed under
 * (e.g. `https://host/panel/`). Absolute and document-relative URLs are
 * returned unchanged, and so is a path that already carries the prefix:
 * Wayfinder bakes the path of `APP_URL` into every `.url()` it generates, so
 * both `/users` and `/panel/users` reach this function on the same deploy.
 *
 * Needed by every hand-written root-relative URL, Inertia's `router`, `form`
 * and `<Link>` included: they resolve `/login` against the origin and drop
 * the sub-path.
 *
 * ponytail: an app deployed under `/x` that also owns a route starting with
 * `/x/` is ambiguous and stays unprefixed; use the Wayfinder URL for it.
 *
 * Deliberately NOT `import.meta.env.BASE_URL`: in a production Laravel/Vite
 * build that is the ASSET base (`/build/`, or a CDN URL), not the application
 * URL prefix — prefixing API calls with it would break every root deployment.
 */
export function withBasePath(path: string): string {
    if (!path.startsWith('/') || path.startsWith('//')) return path;

    const base = appBasePath();
    if (base === '' || path === base || path.startsWith(`${base}/`) || path.startsWith(`${base}?`)) return path;

    return `${base}${path}`;
}

/**
 * The deploy sub-path (no trailing slash), or `''` for a root deploy.
 *
 * Primary source is the server-shared `basePath` prop (Laravel's
 * `getBaseUrl()`), which is also available during SSR: Inertia's `page.url`
 * already includes the sub-path, so comparing it with `location.pathname`
 * finds nothing on a real sub-directory deploy. The comparison stays as the
 * fallback for a proxy that strips the prefix before Laravel sees it (there
 * `page.url` lacks it and the server reports `''`).
 */
function appBasePath(): string {
    try {
        const page = usePage();
        const shared = page.props?.basePath;
        if (typeof shared === 'string' && shared !== '') {
            return shared.replace(/\/+$/, '');
        }

        if (typeof window === 'undefined') return '';

        const pagePath = (page.url ?? '/').split('?')[0] || '/';
        const locationPath = window.location.pathname || '/';

        if (pagePath === '/') {
            return locationPath.replace(/\/+$/, '');
        }

        if (locationPath.endsWith(pagePath)) {
            return locationPath.slice(0, locationPath.length - pagePath.length).replace(/\/+$/, '');
        }
    } catch {
        // usePage() outside a mounted Inertia app (tests, isolated mounts) —
        // treat as a root deploy.
    }

    return '';
}
