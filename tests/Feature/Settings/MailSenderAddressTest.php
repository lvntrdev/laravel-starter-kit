<?php

declare(strict_types=1);

use App\Models\Setting;
use Illuminate\Support\Facades\DB;
use Lvntr\StarterKit\Domain\Setting\Queries\SettingsDefaultsQuery;
use Lvntr\StarterKit\Tests\Stubs\TestSetting;

if (! class_exists(Setting::class)) {
    class_alias(TestSetting::class, Setting::class);
}

it('shows the no-reply example without rewriting configured senders', function (?string $stored, ?string $configured, string $expected) {
    config(['mail.from.address' => $configured]);
    if ($stored !== null) {
        DB::table('settings')->insert(['group' => 'mail', 'key' => 'from_address', 'value' => $stored]);
    }

    expect(app(SettingsDefaultsQuery::class)->mail()['from_address'])->toBe($expected)
        ->and(config('mail.from.address'))->toBe($configured)
        ->and(DB::table('settings')->where('group', 'mail')->where('key', 'from_address')->value('value'))->toBe($stored);
})->with([
    'missing' => [null, null, 'no-reply@example.com'],
    'Laravel default' => [null, 'hello@example.com', 'no-reply@example.com'],
    'saved sample' => ['hello@example.com', 'hello@example.com', 'hello@example.com'],
    'configured' => [null, 'hello@company.test', 'hello@company.test'],
    'custom stored' => ['team@company.test', 'hello@example.com', 'team@company.test'],
]);
