<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Lvntr\StarterKit\Domain\Definition\Actions\SyncDefinitionsAction;

class _02_DefinitionSeeder extends Seeder
{
    /**
     * Sync the arrays below into the definitions table.
     *
     * Entries added in Settings > Definitions are left alone, and so are the
     * label, severity and icon of a system entry that was edited there.
     */
    public function run(): void
    {
        $count = app(SyncDefinitionsAction::class)->execute($this->definitions(), $this->starters());

        $this->command?->info("Definitions seeded: {$count} rows.");
    }

    /**
     * Dictionaries the customer manages in the panel. Inserted once, while the
     * key has no entry yet; afterwards the panel owns them.
     *
     * Same item format as definitions().
     *
     * @return array<string, list<array>>
     */
    private function starters(): array
    {
        return [
            // 'department' => [
            //     ['sales', 'Sales', 0, 'en'],
            //     ['sales', 'Satış', 0, 'tr'],
            // ],
        ];
    }

    /**
     * Definitions the code relies on. The panel can change their label, severity
     * and icon, but cannot add, remove or reorder entries. An entry removed from
     * this array is soft-deleted on the next run.
     *
     * Format per item: [value, label, order, lang?, severity?, icon?, explanation?]
     *
     * @return array<string, list<array>>
     */
    private function definitions(): array
    {
        return [

            // ── User Status ───────────────────────────────────────────────
            'userStatus' => [
                ['active', 'Active', 0, 'en', 'success'],
                ['active', 'Aktif', 0, 'tr', 'success'],
                ['inactive', 'Inactive', 1, 'en', 'danger'],
                ['inactive', 'Pasif', 1, 'tr', 'danger'],
                ['banned', 'Banned', 2, 'en', 'contrast'],
                ['banned', 'Yasaklı', 2, 'tr', 'contrast'],
            ],

            // ── Yes / No ─────────────────────────────────────────────────
            'yesNo' => [
                [1, 'Yes', 0, 'en', 'success'],
                [1, 'Evet', 0, 'tr', 'success'],
                [0, 'No', 1, 'en', 'danger'],
                [0, 'Hayır', 1, 'tr', 'danger'],
            ],

            // ── Identity Type ────────────────────────────────────────────
            'identityType' => [
                [1, 'Turkey', 0, 'en', 'contrast'],
                [1, 'Türkiye', 0, 'tr', 'contrast'],
                [2, 'Foreign', 1, 'en', 'green,soft'],
                [2, 'Yabancı Uyruklu', 1, 'tr', 'green,soft'],
            ],

            // ── Gender ───────────────────────────────────────────────────
            'gender' => [
                ['female', 'Female', 0, 'en'],
                ['female', 'Kadın', 0, 'tr'],
                ['male', 'Male', 1, 'en'],
                ['male', 'Erkek', 1, 'tr'],
            ],

            // ── Currency (General settings) ──────────────────────────────
            'currency' => [
                ['TRY', '₺ Turkish Lira (TRY)', 0, 'en'],
                ['TRY', '₺ Türk Lirası (TRY)', 0, 'tr'],
                ['USD', '$ US Dollar (USD)', 1, 'en'],
                ['USD', '$ ABD Doları (USD)', 1, 'tr'],
                ['EUR', '€ Euro (EUR)', 2, 'en'],
                ['EUR', '€ Euro (EUR)', 2, 'tr'],
                ['GBP', '£ British Pound (GBP)', 3, 'en'],
                ['GBP', '£ İngiliz Sterlini (GBP)', 3, 'tr'],
            ],

            // ── Date Format (General settings) — PHP date() tokens ───────
            'dateFormat' => [
                ['d.m.Y', '31.12.2026 (d.m.Y)', 0, 'en'],
                ['d.m.Y', '31.12.2026 (d.m.Y)', 0, 'tr'],
                ['d-m-Y', '31-12-2026 (d-m-Y)', 1, 'en'],
                ['d-m-Y', '31-12-2026 (d-m-Y)', 1, 'tr'],
                ['d/m/Y', '31/12/2026 (d/m/Y)', 2, 'en'],
                ['d/m/Y', '31/12/2026 (d/m/Y)', 2, 'tr'],
                ['Y-m-d', '2026-12-31 (Y-m-d)', 3, 'en'],
                ['Y-m-d', '2026-12-31 (Y-m-d)', 3, 'tr'],
                ['m/d/Y', '12/31/2026 (m/d/Y)', 4, 'en'],
                ['m/d/Y', '12/31/2026 (m/d/Y)', 4, 'tr'],
            ],

        ];
    }
}
