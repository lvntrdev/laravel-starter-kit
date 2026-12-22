// resources/js/pages/Admin/Settings/components/definitions.ts

/** Vendor route (src/routes/definitions.php); a vendor page cannot rely on the app's generated routes. */
export const DEFINITIONS_URL = '/settings/definitions';

export interface DefinitionEntry {
    id: number;
    value: string;
    /** locale => label */
    labels: Record<string, string>;
    severity: string | null;
    icon: string | null;
    is_active: boolean;
}

export interface DefinitionDictionary {
    key: string;
    is_system: boolean;
    items: DefinitionEntry[];
}
