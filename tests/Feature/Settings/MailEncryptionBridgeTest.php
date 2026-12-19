<?php

use App\Models\Setting;
use App\Providers\SettingsServiceProvider;
use Illuminate\Support\Facades\Mail;
use Lvntr\StarterKit\Domain\Setting\SettingService;
use Lvntr\StarterKit\Tests\Stubs\TestSetting;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

/*
| The panel's SMTP "encryption" choice must change the transport Laravel
| builds: MailManager reads `scheme`, Symfony reads `auto_tls`/`require_tls`;
| a bare `encryption` key is ignored.
*/

if (! class_exists(Setting::class)) {
    class_alias(TestSetting::class, Setting::class);
}

require_once dirname(__DIR__, 3).'/stubs/app/Providers/SettingsServiceProvider.php';

function smtpTransportFor(string $encryption, int $port): EsmtpTransport
{
    app(SettingService::class)->setGroup('mail', [
        'mailer' => 'smtp',
        'host' => 'smtp.example.test',
        'port' => (string) $port,
        'encryption' => $encryption,
    ]);

    (new SettingsServiceProvider(app()))->boot();
    Mail::purge('smtp');

    /** @var EsmtpTransport $transport */
    $transport = Mail::mailer('smtp')->getSymfonyTransport();

    return $transport;
}

it('maps ssl to implicit TLS even on 587', function (): void {
    expect(smtpTransportFor('ssl', 587)->getStream()->isTLS())->toBeTrue();
});

it('maps tls to mandatory STARTTLS without implicit TLS on 587', function (): void {
    $transport = smtpTransportFor('tls', 587);

    expect($transport->getStream()->isTLS())->toBeFalse()
        ->and($transport->isTlsRequired())->toBeTrue();
});

it('maps none to plain SMTP with STARTTLS disabled, even on 465', function (): void {
    $transport = smtpTransportFor('none', 465);

    expect($transport->getStream()->isTLS())->toBeFalse()
        ->and($transport->isAutoTls())->toBeFalse();
});

it('resets every TLS option when the mode changes on top of a previous mode\'s config', function (): void {
    // config:cache bakes the previous mode's values into the base config.
    smtpTransportFor('none', 587);
    $tls = smtpTransportFor('tls', 587);

    expect($tls->isAutoTls())->toBeTrue()
        ->and($tls->isTlsRequired())->toBeTrue()
        ->and($tls->getStream()->isTLS())->toBeFalse();

    smtpTransportFor('ssl', 587);
    $none = smtpTransportFor('none', 587);

    expect($none->isTlsRequired())->toBeFalse()
        ->and($none->getStream()->isTLS())->toBeFalse();
});
