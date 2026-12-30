/** Keep named views (dt:views:*) and unrelated application state intact. */
export function resetTablePreferences(): void {
    for (const key of Object.keys(localStorage)) {
        if (key.startsWith('dt:cols:')) localStorage.removeItem(key);
    }
    for (const key of Object.keys(sessionStorage)) {
        if (key.startsWith('dt:')) sessionStorage.removeItem(key);
    }

    // URL filters take precedence over storage, but only on URL-synced tables.
    if (!document.querySelector('.sk-dt[data-sync-url="true"]')) return;

    const url = new URL(window.location.href);
    for (const key of [...url.searchParams.keys()]) {
        if (['page', 'per_page', 'sort'].includes(key) || key.startsWith('filter[')) {
            url.searchParams.delete(key);
        }
    }
    window.history.replaceState(window.history.state, '', url);
}
