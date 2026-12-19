import { afterEach, describe, expect, it, vi } from 'vitest';
import { triggerDownloads } from '../triggerDownloads';

afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
});

describe('triggerDownloads', () => {
    it('starts a separate download for every URL, spaced apart', () => {
        vi.useFakeTimers();
        const clicked: Array<{ href: string | null; download: boolean }> = [];
        vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function (this: HTMLAnchorElement) {
            clicked.push({ href: this.getAttribute('href'), download: this.hasAttribute('download') });
        });

        triggerDownloads(['/a', '/b', '/c']);
        vi.advanceTimersByTime(0);
        expect(clicked).toHaveLength(1);

        vi.runAllTimers();
        expect(clicked).toEqual([
            { href: '/a', download: true },
            { href: '/b', download: true },
            { href: '/c', download: true },
        ]);
        expect(document.querySelectorAll('a')).toHaveLength(0);
    });
});
