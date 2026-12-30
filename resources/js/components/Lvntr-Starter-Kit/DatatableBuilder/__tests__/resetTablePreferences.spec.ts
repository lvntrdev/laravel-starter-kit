import { afterEach, expect, it } from 'vitest';
import { resetTablePreferences } from '../resetTablePreferences';

afterEach(() => {
    localStorage.clear();
    sessionStorage.clear();
    document.body.replaceChildren();
    history.replaceState(null, '', '/');
});

it('resets table columns and filters while keeping named views and unrelated state', () => {
    localStorage.setItem('dt:cols:/users', '{}');
    localStorage.setItem('dt:views:/users', 'saved');
    localStorage.setItem('theme', 'dark');
    sessionStorage.setItem('dt:/users', '{}');
    sessionStorage.setItem('dt:/logs:reload', '1');
    sessionStorage.setItem('form', 'draft');
    document.body.innerHTML = '<div class="sk-dt" data-sync-url="true"></div>';
    history.replaceState({ kept: true }, '', '/users?tab=list&page=3&per_page=5&filter[search]=abc&sort=name#top');

    resetTablePreferences();

    expect(Object.keys(localStorage).sort()).toEqual(['dt:views:/users', 'theme']);
    expect(Object.keys(sessionStorage)).toEqual(['form']);
    expect(location.search + location.hash).toBe('?tab=list#top');
    expect(history.state).toEqual({ kept: true });
});

it('does not remove page parameters without a URL-synced datatable', () => {
    document.body.innerHTML = '<div class="sk-dt" data-sync-url="false"></div>';
    history.replaceState(null, '', '/reports?page=4');
    resetTablePreferences();
    expect(location.search).toBe('?page=4');
});
