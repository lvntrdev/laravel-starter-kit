<?php

use Illuminate\Console\OutputStyle;
use Illuminate\Console\View\Components\Factory as ComponentsFactory;
use Illuminate\Filesystem\Filesystem;
use Lvntr\StarterKit\Console\Commands\UpdateCommand;
use Lvntr\StarterKit\StarterKitServiceProvider;
use Lvntr\StarterKit\Tests\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

uses(TestCase::class);

/*
| A fresh `sk:install` ejects User + Role into app/Domain and publishes the thin
| App\Exceptions\ApiException stub. Neither shadows vendor by accident, so the
| SHADOW notice must stay quiet about them — and still report a real stale copy.
*/

function vrnNotice(array $registry, string $method = 'printVendorResidentNotice'): string
{
    $hashFile = tempnam(sys_get_temp_dir(), 'sk_vrn_');
    file_put_contents($hashFile, json_encode(['_format' => 'v2'] + $registry));
    config(['starter-kit.published_hashes' => $hashFile]);

    $command = new UpdateCommand;
    (new ReflectionProperty($command, 'files'))->setValue($command, new Filesystem);
    $buffer = new BufferedOutput;
    $style = new OutputStyle(new ArrayInput([], $command->getDefinition()), $buffer);
    $command->setOutput($style);
    (new ReflectionProperty($command, 'components'))->setValue($command, new ComponentsFactory($style));

    try {
        (new ReflectionMethod($command, $method))->invoke($command);
    } finally {
        unlink($hashFile);
    }

    return $buffer->fetch();
}

beforeEach(function (): void {
    $this->fs = new Filesystem;
    $this->createdDomains = array_values(array_filter(
        [base_path('app/Domain/User'), base_path('app/Domain/Role')],
        fn (string $dir): bool => ! is_dir($dir),
    ));
    $this->fs->ensureDirectoryExists(base_path('app/Domain/User/Actions'));
    $this->fs->ensureDirectoryExists(base_path('app/Domain/Role/Actions'));
    $this->fs->ensureDirectoryExists(base_path('app/Exceptions'));
    $this->apiException = base_path('app/Exceptions/ApiException.php');
    $this->hadApiException = file_exists($this->apiException);
    $this->originalApiException = $this->hadApiException ? file_get_contents($this->apiException) : null;
});

afterEach(function (): void {
    foreach ($this->createdDomains as $dir) {
        $this->fs->deleteDirectory($dir);
    }

    $this->hadApiException
        ? file_put_contents($this->apiException, $this->originalApiException)
        : @unlink($this->apiException);
});

it('stays quiet about ejected domains and the untouched ApiException stub', function (): void {
    copy(StarterKitServiceProvider::stubsPath('app/Exceptions/ApiException.php'), $this->apiException);

    $output = vrnNotice([
        'app/Domain/User/Actions/CreateUserAction.php' => '__ejected__',
        'app/Domain/Role/Actions/CreateRoleAction.php' => '__ejected__',
    ]);

    expect($output)->not->toContain('SHADOW');
});

it('still reports an unstamped domain copy and an edited ApiException', function (): void {
    file_put_contents($this->apiException, "<?php\n// edited\n");

    $output = vrnNotice([
        'app/Domain/User/Actions/CreateUserAction.php' => '__ejected__',
    ]);

    expect($output)->toContain('SHADOW')
        ->toContain('app/Domain/Role/Actions/')
        ->toContain('app/Exceptions/ApiException.php')
        ->not->toContain('app/Domain/User/Actions/');
});

it('names the ejected files whose package version differs', function (): void {
    $eject = function (string $path, string $extra = ''): void {
        $source = file_get_contents(dirname(__DIR__, 3).'/src/'.substr($path, 4));
        file_put_contents(base_path($path), str_replace('Lvntr\\StarterKit\\Domain\\Role\\', 'App\\Domain\\Role\\', $source).$extra);
    };
    $eject('app/Domain/Role/Actions/CreateRoleAction.php');
    $eject('app/Domain/Role/Actions/DeleteRoleAction.php', "\n// older\n");

    $output = vrnNotice([
        'app/Domain/Role/Actions/CreateRoleAction.php' => '__ejected__',
        'app/Domain/Role/Actions/DeleteRoleAction.php' => '__ejected__',
        'app/Domain/Role/Actions/Gone.php' => '__ejected__',
    ], 'printEjectedDriftNotice');

    expect($output)->toContain('app/Domain/Role/Actions/DeleteRoleAction.php')
        ->not->toContain('CreateRoleAction', 'Gone.php')
        ->and(vrnNotice(['app/Domain/Role/Actions/CreateRoleAction.php' => '__ejected__'], 'printEjectedDriftNotice'))->toBe('');
});

it('never overwrites the provider files the installer edits, even with --force', function (): void {
    $never = (new ReflectionClassConstant(UpdateCommand::class, 'NEVER_UPDATE_PATHS'))->getValue();

    expect($never)->toContain('app/Providers/DomainServiceProvider.php')
        ->toContain('bootstrap/providers.php');
});
