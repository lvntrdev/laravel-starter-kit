/**
 * Client-side `<input accept>` check: comma-separated MIME types, `type/*`
 * wildcards or `.ext` extensions. An empty/absent pattern accepts everything.
 */
export function matchesAccept(name: string, mimeType: string, accept?: string | null): boolean {
    if (!accept) return true;
    const patterns = accept
        .split(',')
        .map((p) => p.trim().toLowerCase())
        .filter(Boolean);
    if (!patterns.length) return true;

    const lowerName = name.toLowerCase();
    const type = mimeType.toLowerCase();

    return patterns.some((pattern) => {
        if (pattern.startsWith('.')) return lowerName.endsWith(pattern);
        if (pattern.endsWith('/*')) return type.startsWith(pattern.slice(0, -1));
        return type === pattern;
    });
}
