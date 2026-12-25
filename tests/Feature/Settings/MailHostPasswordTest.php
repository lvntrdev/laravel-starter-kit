<?php

/*
| The stored SMTP password belongs to the host it was entered for. Saving
| another host without typing it again would send it there on the next mail.
*/

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Lvntr\StarterKit\Http\Requests\Admin\Settings\UpdateMailSettingsRequest;
use Lvntr\StarterKit\Tests\Stubs\TestSetting;

if (! class_exists(Setting::class)) {
    class_alias(TestSetting::class, Setting::class);
}

/** @param  array<string, mixed>  $over */
function mhpNeedsPassword(array $over): bool
{
    $request = UpdateMailSettingsRequest::create('/settings/mail', 'PUT', $over + [
        'mailer' => 'smtp', 'host' => 'smtp-a.example.test', 'port' => 587, 'username' => 'box', 'password' => '',
        'encryption' => 'none', 'from_address' => 'panel@example.test', 'from_name' => 'Panel',
    ]);

    return Validator::make($request->all(), $request->rules())->errors()->has('password');
}

it('asks for the password again when the SMTP host changes', function (string $source): void {
    config(['mail.mailers.smtp.host' => null, 'mail.mailers.smtp.password' => 'synthetic-value']);

    if ($source === 'env') {
        config(['mail.mailers.smtp.host' => 'smtp-a.example.test']);
    } else {
        DB::table('settings')->insert(['group' => 'mail', 'key' => 'host', 'value' => 'smtp-a.example.test']);
        Cache::flush();
    }

    expect(mhpNeedsPassword(['host' => 'smtp-b.example.test']))->toBeTrue()
        ->and(mhpNeedsPassword(['host' => 'smtp-b.example.test', 'mailer' => 'log']))->toBeTrue()
        ->and(mhpNeedsPassword(['host' => 'smtp-b.example.test', 'password' => 'typed-value']))->toBeFalse()
        ->and(mhpNeedsPassword([]))->toBeFalse()
        ->and(mhpNeedsPassword(['host' => ' SMTP-A.example.test ', 'port' => 465]))->toBeFalse()
        // Blank drops a stored host for the .env one; without a stored host nothing changes.
        ->and(mhpNeedsPassword(['host' => '', 'mailer' => 'log']))->toBe($source === 'settings');
})->with(['settings', 'env']);

it('still asks for a first SMTP password and not for another mailer', function (): void {
    config(['mail.mailers.smtp.host' => null, 'mail.mailers.smtp.password' => null]);

    expect(mhpNeedsPassword([]))->toBeTrue()->and(mhpNeedsPassword(['mailer' => 'log']))->toBeFalse();
});
