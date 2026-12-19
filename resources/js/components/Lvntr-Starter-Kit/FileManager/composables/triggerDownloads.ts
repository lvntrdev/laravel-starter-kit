/** Chrome drops downloads past the tenth when they all start in the same instant. */
const DOWNLOAD_INTERVAL_MS = 250;

/**
 * Starts one browser download per URL. Assigning `window.location.href` in a
 * loop cancels every pending navigation but the last, so only one file arrives;
 * an anchor with `download` starts a download instead of a navigation. The URLs
 * must be same-origin (browsers ignore `download` otherwise); the file name
 * comes from the response's Content-Disposition.
 */
export function triggerDownloads(urls: string[]): void {
    urls.forEach((url, index) => {
        setTimeout(() => {
            const link = document.createElement('a');
            link.href = url;
            link.download = '';
            document.body.appendChild(link);
            link.click();
            link.remove();
        }, index * DOWNLOAD_INTERVAL_MS);
    });
}
