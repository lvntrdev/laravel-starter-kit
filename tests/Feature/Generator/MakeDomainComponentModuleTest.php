<?php

/*
| routes/web.php loads components-route.php outside check.permission, for the
| component showcase older projects still ship. A module named Component gets the
| same filename and has to be checked like any other.
|
| bootGeneratorTree() lives in MakeDomainCommandTest.php, so run the directory.
*/

use Illuminate\Filesystem\Filesystem;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;

afterEach(function () {
    if (isset($this->generatorTree)) {
        (new Filesystem)->deleteDirectory($this->generatorTree);
    }
});

/** Load the shipped routes/web.php next to this components-route.php. */
function gcmLoadRoutes(string $dir, string $components): void
{
    file_put_contents($dir.'/routes/web/components-route.php', $components);
    copy(dirname(__DIR__, 3).'/stubs/routes/web.php', $dir.'/routes/web.php');

    Route::middleware('web')->group($dir.'/routes/web.php');
    Route::getRoutes()->refreshNameLookups();
}

/** @return list<string> Middleware on the route itself; the controller is not loaded. */
function gcmMiddleware(string $name): array
{
    return Route::getRoutes()->getByName($name)->middleware();
}

function gcmGenerate(): string
{
    $dir = bootGeneratorTree();
    mkdir($dir.'/routes/web', 0755, true);

    Artisan::call('make:sk-domain', [
        'name' => 'Component', '--fields' => 'title:string', '--id-type' => 'id', '--admin' => true, '--no-api' => true,
        '--no-events' => true, '--no-soft-deletes' => true, '--vue' => 'none', '--no-interaction' => true,
    ]);

    return $dir;
}

it('puts a generated Component module behind check.permission', function () {
    $dir = gcmGenerate();
    $file = file_get_contents($dir.'/routes/web/components-route.php');

    // Its own guard: an app whose routes/web.php is older needs it.
    Route::middleware('web')->group($dir.'/routes/web/components-route.php');
    Route::getRoutes()->refreshNameLookups();

    foreach (['components.destroy', 'components.store', 'components.data'] as $name) {
        expect(gcmMiddleware($name))->toContain('check.permission');
    }

    // A file generated before that guard: routes/web.php has to add it.
    Route::setRoutes(new RouteCollection);
    gcmLoadRoutes($dir, str_replace("->middleware('check.permission')", '', $file));

    foreach (['components.destroy', 'components.store', 'components.data'] as $name) {
        expect(gcmMiddleware($name))->toContain('check.permission');
    }
});

it('keeps an old showcase file outside check.permission', function () {
    $dir = bootGeneratorTree();
    mkdir($dir.'/routes/web', 0755, true);

    gcmLoadRoutes($dir, <<<'PHP'
        <?php

        use App\Http\Controllers\Admin\ComponentShowcaseController;
        use Illuminate\Support\Facades\Route;

        Route::get('/components/demo', [ComponentShowcaseController::class, 'index'])->middleware('role:system_admin')->name('components.demo');
        PHP);

    expect(gcmMiddleware('components.demo'))->toContain('role:system_admin')->not->toContain('check.permission');
});
