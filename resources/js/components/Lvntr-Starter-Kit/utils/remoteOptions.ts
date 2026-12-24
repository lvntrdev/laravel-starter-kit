/** One option row as the server returned it; its keys follow `optionLabel` / `optionValue`. */
export type RemoteOption = Record<string, unknown>;

/** Rows asked for per search. */
export const REMOTE_OPTIONS_LIMIT = 20;

/** Ids sent per label lookup; the server's `RemoteOptions` helper refuses more. */
const IDS_PER_REQUEST = 100;

type Get = <T>(url: string) => Promise<T>;

function withParams(url: string, params: URLSearchParams): string {
    return `${url}${url.includes('?') ? '&' : '?'}${params.toString()}`;
}

/** `GET url?q=…&limit=20` — the options that match the typed text. */
export async function searchRemoteOptions(get: Get, url: string, query: string): Promise<RemoteOption[]> {
    const params = new URLSearchParams({ q: query, limit: String(REMOTE_OPTIONS_LIMIT) });

    return (await get<RemoteOption[] | null>(withParams(url, params))) ?? [];
}

/** `GET url?ids[]=…` — the options behind values that are already selected. */
export async function resolveRemoteOptions(get: Get, url: string, ids: unknown[]): Promise<RemoteOption[]> {
    const requests: Promise<RemoteOption[] | null>[] = [];

    for (let i = 0; i < ids.length; i += IDS_PER_REQUEST) {
        const params = new URLSearchParams(ids.slice(i, i + IDS_PER_REQUEST).map((id) => ['ids[]', String(id)]));
        requests.push(get<RemoteOption[] | null>(withParams(url, params)));
    }

    return (await Promise.all(requests)).flatMap((rows) => rows ?? []);
}
