<?php

/*
|--------------------------------------------------------------------------
| MakeDomainCommand — records with a relation or a password can be saved
|--------------------------------------------------------------------------
|
| The generated module is loaded and driven over HTTP. gftModule() lives in
| MakeDomainFieldTypesTest.php, so run the directory, not this file alone.
|
*/

use App\Models\SkGenBadge;
use App\Models\SkGenDeal;
use App\Models\SkGenLogin;
use App\Models\SkGenPlace;
use App\Models\SkGenRemark;
use App\Models\SkGenRemarkOwner;
use App\Models\SkGenRemarkUuid;
use App\Models\SkGenTicket;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Lvntr\StarterKit\Http\Middleware\CheckResourcePermission;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionServiceProvider;
use Spatie\Translatable\HasTranslations;

afterEach(function () {
    CheckResourcePermission::flushCache(); // static, it would outlive this test

    if (isset($this->generatorAutoloader)) {
        spl_autoload_unregister($this->generatorAutoloader);
    }

    if (isset($this->generatorTree)) {
        (new Filesystem)->deleteDirectory($this->generatorTree);
    }
});

/** The related model of the tickets, with its table and two rows. */
function gdrelOwners(): void
{
    if (! class_exists('App\\Models\\SkGenRemarkOwner')) {
        eval('namespace App\\Models; class SkGenRemarkOwner extends \\'.Model::class.' { use \\'.HasFactory::class.'; protected $guarded = []; }');
        eval('namespace Database\\Factories; class SkGenRemarkOwnerFactory extends \\Illuminate\\Database\\Eloquent\\Factories\\Factory { protected $model = \\App\\Models\\SkGenRemarkOwner::class; public function definition(): array { return ["name" => "Fake"]; } }');
    }

    Schema::create('sk_gen_remark_owners', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->timestamps();
    });
    SkGenRemarkOwner::query()->create(['name' => 'Ada']);
    SkGenRemarkOwner::query()->create(['name' => 'Grace']);
}

/** @return array<string, mixed> */
function gdrelArgs(array $extra): array
{
    return gftArgs($extra + ['--id-type' => 'id', '--with' => 'factory', '--relations' => null]);
}

it('saves a record that belongs to another one, through the panel and the API', function () {
    gdrelOwners();
    $dir = gftModule(gdrelArgs(['name' => 'SkGenTicket', '--fields' => 'subject:string', '--relations' => 'belongsTo:SkGenRemarkOwner']));
    $uri = '/sk_gen_tickets';
    $owner = fn (): int => (int) DB::table('sk_gen_tickets')->orderByDesc('id')->value('sk_gen_remark_owner_id');

    $this->from('/form')->post($uri, ['subject' => 'Panel'])->assertSessionHasErrors('sk_gen_remark_owner_id');
    $this->from('/form')->post($uri, ['subject' => 'Panel', 'sk_gen_remark_owner_id' => 99])->assertSessionHasErrors('sk_gen_remark_owner_id');
    $this->from('/form')->post($uri, ['subject' => 'Panel', 'sk_gen_remark_owner_id' => 1])->assertSessionHasNoErrors();
    expect($owner())->toBe(1);

    $id = $this->postJson('/api'.$uri, ['subject' => 'Api', 'sk_gen_remark_owner_id' => 2])->assertCreated()->json('data.id');
    expect($owner())->toBe(2);

    $this->putJson("/api{$uri}/{$id}", ['subject' => 'Renamed'])->assertOk();
    expect($owner())->toBe(2);

    $this->put("{$uri}/{$id}", ['subject' => 'Moved', 'sk_gen_remark_owner_id' => 1])->assertSessionHasNoErrors();
    expect($owner())->toBe(1)
        ->and($this->getJson("{$uri}/{$id}/data")->json('data.sk_gen_ticket.sk_gen_remark_owner_id'))->toBe(1)
        ->and(SkGenTicket::factory()->create()->sk_gen_remark_owner->name)->toBe('Fake');

    // The form's select: searched on the server, gated by the related resource's own permission.
    expect(route('sk_gen_tickets.sk_gen_remark_owners.options', [], false))->toBe("{$uri}/options/sk_gen_remark_owners")
        ->and($this->getJson("{$uri}/options/sk_gen_remark_owners?q=gra")->assertOk()->json('data'))->toBe([['label' => 'Grace', 'value' => 2]])
        ->and(file_get_contents($dir.'/resources/js/pages/Admin/SkGenTickets/components/SkGenTicketForm.vue'))
        ->toContain("FB.select().key('sk_gen_remark_owner_id').label('Sk Gen Remark Owner').remoteSearch(skGenTickets.sk_gen_remark_owners.options.url()),")
        ->and(file_get_contents($dir.'/resources/js/pages/Admin/SkGenTickets/Index.vue'))->not->toContain('sk_gen_remark_owner_id');
});

it('searches a translated related record by its text and needs the read permission of that record', function () {
    if (! class_exists('App\\Models\\SkGenPlace')) {
        eval('namespace App\\Models; class SkGenPlace extends \\'.Model::class.' { use \\'.HasTranslations::class.'; public $timestamps = false; protected $guarded = []; public array $translatable = ["title"]; }');
    }
    Schema::create('sk_gen_places', function (Blueprint $table) {
        $table->id();
        $table->json('title');
    });

    $dir = gftModule(gdrelArgs(['name' => 'SkGenVisit', '--fields' => 'subject:string', '--relations' => 'belongsTo:SkGenPlace']));
    SkGenPlace::query()->create(['title' => ['en' => 'Harbour', 'tr' => 'Liman']]);
    SkGenPlace::query()->create(['title' => ['en' => 'Museum', 'tr' => 'Saray']]);

    config()->set('permission.teams', false);
    app()->register(PermissionServiceProvider::class);
    CheckResourcePermission::flushCache();
    gexTables();
    Route::middleware(['web', 'check.permission'])->group($dir.'/routes/web/sk_gen_visits-route.php');
    Route::getRoutes()->refreshNameLookups();

    $user = GexTestUser::query()->create(['name' => 'Clerk', 'timezone' => null]);
    $user->givePermissionTo(Permission::findOrCreate('sk_gen_visits.read'), Permission::findOrCreate('sk_gen_visits.create'));
    $options = fn (string $q = '') => $this->actingAs($user)->getJson("/sk_gen_visits/options/sk_gen_places?q={$q}");

    $options()->assertForbidden(); // the related resource is not registered
    $permission = Permission::findOrCreate('sk_gen_places.read');
    CheckResourcePermission::flushCache();
    $options()->assertForbidden();

    $user->givePermissionTo($permission);
    $options()->assertOk()->assertJsonCount(2, 'data');
    expect($options('liman')->json('data'))->toBe([['label' => 'Harbour', 'value' => 1]])
        ->and($options('museum')->json('data.*.value'))->toBe([2])
        ->and($options('en')->json('data'))->toBe([]); // a language key of the raw JSON, not a text
});

it('saves a record with a morphTo relation and leaves its target to the code', function () {
    gdrelOwners();
    $dir = gftModule(gdrelArgs(['name' => 'SkGenRemark', '--fields' => 'body:string', '--relations' => 'morphTo:remarkable']));

    // A class name from the browser must not reach the column.
    $this->from('/form')->post('/sk_gen_remarks', ['body' => 'Alone', 'remarkable_type' => 'App\\Models\\User', 'remarkable_id' => 1])->assertSessionHasNoErrors();
    $remark = SkGenRemark::query()->sole();
    expect($remark->remarkable_type)->toBeNull()->and($remark->remarkable_id)->toBeNull();

    $remark->remarkable()->associate(SkGenRemarkOwner::query()->first())->save();
    expect($remark->fresh()->remarkable->name)->toBe('Ada');

    // The kit's own models have UUID keys.
    if (! class_exists('App\\Models\\SkGenRemarkUuid')) {
        eval('namespace App\\Models; class SkGenRemarkUuid extends \\'.Model::class.' { use \\'.HasUuids::class.'; public $timestamps = false; }');
    }
    Schema::create('sk_gen_remark_uuids', fn (Blueprint $table) => $table->uuid('id'));
    $target = SkGenRemarkUuid::query()->create();
    $remark->remarkable()->associate($target)->save();
    expect($remark->fresh()->remarkable->is($target))->toBeTrue()
        ->and(file_get_contents(glob($dir.'/database/migrations/*.php')[0]))->toContain("string('remarkable_id', 36)")->not->toContain('nullableMorphs');
});

it('relates a record to a model in a sub-namespace', function () {
    if (! class_exists('App\\Models\\SkGenSub\\Pupil')) {
        eval('namespace App\\Models\\SkGenSub; class Pupil extends \\'.Model::class.' { protected $table = "sk_gen_sub_pupils"; public $timestamps = false; protected $guarded = []; }');
    }
    Schema::create('sk_gen_sub_pupils', function (Blueprint $table) {
        $table->id();
        $table->string('name');
    });
    DB::table('sk_gen_sub_pupils')->insert(['name' => 'Ada']);
    $dir = gftModule(gdrelArgs(['name' => 'SkGenBadge', '--fields' => 'subject:string', '--relations' => 'belongsTo:SkGenSub/Pupil,hasMany:SkGenSub/Mark,belongsTo:Bad(Name']));

    expect(Artisan::output())->toContain("'Bad(Name' is not a model name");
    $this->from('/form')->post('/sk_gen_badges', ['subject' => 'A', 'pupil_id' => 9])->assertSessionHasErrors('pupil_id');
    $this->from('/form')->post('/sk_gen_badges', ['subject' => 'A', 'pupil_id' => 1])->assertSessionHasNoErrors();

    expect(SkGenBadge::query()->sole()->pupil->name)->toBe('Ada')
        ->and($this->getJson(route('sk_gen_badges.sk_gen_sub_pupils.options', [], false))->assertOk()->json('data'))->toBe([['label' => 'Ada', 'value' => 1]])
        ->and(file_get_contents($dir.'/app/Models/SkGenBadge.php'))->toContain('function marks()')->toContain('hasMany(SkGenSub\\Mark::class)');
});

it('names the table of a nested related model that does not exist yet as its module would', function () {
    $dir = bootGeneratorTree();

    expect(Artisan::call('make:sk-domain', gdrelArgs(['name' => 'SkGenLater', '--fields' => 'subject:string', '--relations' => 'belongsTo:SkGenSub/Unborn'])))->toBe(0)
        ->and(file_get_contents(glob($dir.'/database/migrations/*.php')[0]))->toContain("foreignId('unborn_id')->constrained('sk_gen_sub_unborns')");
});

it('writes a foreign key given as a field only once', function () {
    $dir = bootGeneratorTree();

    expect(Artisan::call('make:sk-domain', gdrelArgs(['name' => 'SkGenTwice', '--fields' => 'subject:string,owner_id:integer', '--relations' => 'belongsTo:Owner'])))->toBe(0);
    $migration = file_get_contents(glob($dir.'/database/migrations/*.php')[0]);

    expect(substr_count($migration, "'owner_id'"))->toBe(1)
        ->and($migration)->toContain("foreignId('owner_id')->constrained()");
});

it('follows the key and the table of an existing related model', function () {
    if (! class_exists('App\\Models\\SkGenKeyed')) {
        eval('namespace App\\Models; class SkGenKeyed extends \\'.Model::class.' { use \\'.HasUuids::class.'; protected $table = "sk_gen_custom"; }');
    }
    Schema::create('sk_gen_custom', fn (Blueprint $table) => $table->uuid('id'));
    $dir = bootGeneratorTree();

    Artisan::call('make:sk-domain', gdrelArgs(['name' => 'SkGenNest/Part', '--fields' => 'subject:string', '--relations' => 'belongsTo:SkGenKeyed']));

    expect(file_get_contents(glob($dir.'/database/migrations/*.php')[0]))->toContain("foreignUuid('sk_gen_keyed_id')->constrained('sk_gen_custom')")
        ->and(file_get_contents($dir.'/app/Http/Requests/Api/SkGenNest/Part/StorePartRequest.php'))->toContain("['required', 'uuid', 'exists:sk_gen_custom,id']")
        ->and(file_get_contents($dir.'/app/Domain/SkGenNest/Part/DTOs/PartDTO.php'))->toContain('public string $sk_gen_keyed_id')
        ->and(file_get_contents($dir.'/app/Http/Controllers/Admin/SkGenNest/PartController.php'))->toContain("\\App\\Models\\SkGenKeyed::query()->orderBy('id')")->toContain('TODO: no name column');
});

it('uses the primary key and the resource name of a related model that has its own of both', function () {
    if (! class_exists('App\\Models\\SkGenClient')) {
        eval('namespace App\\Models; class SkGenClient extends \\'.Model::class.' { protected $table = "sk_gen_crm"; protected $primaryKey = "client_no"; public $timestamps = false; protected $guarded = []; }');
    }
    Schema::create('sk_gen_crm', function (Blueprint $table) {
        $table->id('client_no');
        $table->string('name');
    });
    DB::table('sk_gen_crm')->insert(['client_no' => 7, 'name' => 'Ada']);
    $dir = gftModule(gdrelArgs(['name' => 'SkGenDeal', '--fields' => 'subject:string', '--relations' => 'belongsTo:SkGenClient']));

    // The generated factory cannot create a client: it has no factory of its own.
    expect(Artisan::output())->toContain('SkGenClient has no factory that fills its columns')
        ->and(file_get_contents(glob($dir.'/database/migrations/*.php')[0]))->toContain("foreignId('sk_gen_client_id')->constrained('sk_gen_crm', 'client_no')");

    $this->from('/form')->post('/sk_gen_deals', ['subject' => 'A', 'sk_gen_client_id' => 8])->assertSessionHasErrors('sk_gen_client_id');
    $this->from('/form')->post('/sk_gen_deals', ['subject' => 'A', 'sk_gen_client_id' => 7])->assertSessionHasNoErrors();

    expect(SkGenDeal::query()->sole()->sk_gen_client->name)->toBe('Ada')
        // Named after the module, not the table: that is what its permission is called.
        ->and($this->getJson(route('sk_gen_deals.sk_gen_clients.options', ['ids' => ['7']], false))->assertOk()->json('data'))->toBe([['label' => 'Ada', 'value' => 7]])
        ->and(file_get_contents($dir.'/resources/js/pages/Admin/SkGenDeals/components/SkGenDealForm.vue'))->toContain('skGenDeals.sk_gen_clients.options.url()');
});

it('warns about an empty related factory without running any', function () {
    $dir = bootGeneratorTree();

    foreach (['SkGenBlank' => 'return [ /* nothing yet */ ];', 'SkGenBusy' => 'throw new \\RuntimeException("factory was run");'] as $name => $body) {
        if (! class_exists("App\\Models\\{$name}")) {
            eval('namespace App\\Models; class '.$name.' extends \\'.Model::class.' { use \\'.HasFactory::class.'; }');
            file_put_contents($dir."/{$name}Factory.php", "<?php\nnamespace Database\\Factories;\nclass {$name}Factory extends \\Illuminate\\Database\\Eloquent\\Factories\\Factory\n{\n    public function definition(): array\n    {\n        {$body}\n    }\n\n    public function configure(): static\n    {\n        throw new \\RuntimeException('factory was created');\n    }\n}\n");
            require $dir."/{$name}Factory.php";
        }
    }

    if (! class_exists('App\\Models\\SkGenBare')) {
        eval('namespace App\\Models; class SkGenBare extends \\'.Model::class.' { use \\'.HasFactory::class.'; }');
    }

    if (! class_exists('App\\Models\\SkGenOwn')) {
        eval('namespace App\\Models; class SkGenOwn extends \\'.Model::class.' { use \\'.HasFactory::class.'; protected static function newFactory() { throw new \\RuntimeException("factory was created"); } }');
        eval('namespace App\\Models; #[\\'.UseFactory::class.'(\\Database\\Factories\\SkGenBlankFactory::class)] class SkGenNamed extends \\'.Model::class.' { use \\'.HasFactory::class.'; }');
        eval('namespace App\\Models; class SkGenProperty extends \\'.Model::class.' { use \\'.HasFactory::class.'; protected static $factory = \\Database\\Factories\\SkGenBusyFactory::class; }');
    }

    expect(Artisan::call('make:sk-domain', gdrelArgs(['name' => 'SkGenTwice', '--fields' => 'subject:string', '--relations' => 'belongsTo:SkGenBlank,belongsTo:SkGenBusy,belongsTo:SkGenBare,belongsTo:SkGenOwn,belongsTo:SkGenNamed,belongsTo:SkGenProperty', '--dry-run' => true])))->toBe(0)
        ->and(Artisan::output())->toContain('SkGenBlank has no factory that fills')->toContain('SkGenBare has no factory that fills')->toContain('SkGenNamed has no factory that fills')
        ->not->toContain('SkGenBusy has no factory')->not->toContain('SkGenOwn has no factory')->not->toContain('SkGenProperty has no factory');
});

it('warns instead of stopping when the application cannot name a factory', function () {
    bootGeneratorTree();
    $resolver = new ReflectionProperty(Factory::class, 'factoryNameResolver');
    $before = $resolver->getValue();

    if (! class_exists('App\\Models\\SkGenUnmapped')) {
        eval('namespace App\\Models; class SkGenUnmapped extends \\'.Model::class.' { use \\'.HasFactory::class.'; }');
        eval('namespace App\\Models; class SkGenCustom extends \\'.Model::class.' { use \\'.HasFactory::class.'; public static function factory() { throw new \\RuntimeException("factory was created"); } }');
    }

    Factory::guessFactoryNamesUsing(fn (string $model) => throw new RuntimeException("No factory for {$model}"));

    try {
        expect(Artisan::call('make:sk-domain', gdrelArgs(['name' => 'SkGenThrice', '--fields' => 'subject:string', '--relations' => 'belongsTo:SkGenUnmapped,belongsTo:SkGenCustom', '--dry-run' => true])))->toBe(0)
            ->and(Artisan::output())->toContain('SkGenUnmapped has no factory that fills')->not->toContain('SkGenCustom has no factory');
    } finally {
        $resolver->setValue(null, $before);
    }
});

it('reads uuid and ulid foreign keys from an existing migration', function () {
    $dir = bootGeneratorTree();
    file_put_contents($dir.'/database/migrations/2026_01_01_000000_create_sk_gen_reads_table.php', <<<'PHP'
<?php
// $table->id(); $table->string('subject'); $table->foreignUuid('customer_id'); $table->foreignUlid('branch_id'); $table->foreignId('agent_id'); $table->timestamps();
PHP);
    file_put_contents($dir.'/database/migrations/2026_01_01_000001_create_sk_gen_shares_table.php', <<<'PHP'
<?php
// $table->foreignUuid('id')->primary(); $table->string('subject'); $table->timestamps();
PHP);

    expect(Artisan::call('make:sk-domain', gdrelArgs(['name' => 'SkGenRead', '--fields' => null, '--from-migration' => 'create_sk_gen_reads', '--relations' => 'belongsTo:Customer'])))->toBe(0)
        ->and(file_get_contents(glob($dir.'/app/Domain/SkGenRead/DTOs/*.php')[0]))
        ->toContain('string $customer_id')->toContain('string $branch_id')->toContain('int $agent_id')
        ->and(file_get_contents(glob($dir.'/app/Http/Requests/Api/SkGenRead/Store*.php')[0]))->toContain("'uuid', 'exists:customers,id'");

    // A primary key shared with another table is the key, not a field.
    expect(Artisan::call('make:sk-domain', gdrelArgs(['name' => 'SkGenShare', '--fields' => null, '--from-migration' => 'create_sk_gen_shares'])))->toBe(0)
        ->and(Artisan::output())->toContain('comes from another table')
        ->and(file_get_contents($dir.'/app/Models/SkGenShare.php'))->toContain('HasUuids')->not->toContain("'id'");
});

it('asks the related model when a text key column can hold a uuid or a ulid', function (string $type, string $rule) {
    $dir = bootGeneratorTree();

    if (! class_exists('App\\Models\\SkGenUlidOwner')) {
        eval('namespace App\\Models; class SkGenUlidOwner extends \\Illuminate\\Database\\Eloquent\\Model { use \\Illuminate\\Database\\Eloquent\\Concerns\\HasUlids; }');
    }

    DB::statement("CREATE TABLE sk_gen_texts (id integer primary key, subject varchar(255), sk_gen_ulid_owner_id {$type}, sk_gen_unborn_id varchar(255), created_at datetime, updated_at datetime)");

    expect(Artisan::call('make:sk-domain', gdrelArgs(['name' => 'SkGenText', '--fields' => null, '--from-table' => 'sk_gen_texts', '--relations' => 'belongsTo:SkGenUlidOwner,belongsTo:SkGenUnborn'])))->toBe(0)
        ->and(file_get_contents(glob($dir.'/app/Http/Requests/Api/SkGenText/Store*.php')[0]))
        ->toContain("'{$rule}', 'exists:sk_gen_ulid_owners,id'")
        // No such model yet: a text column is still no integer key.
        ->toContain("'uuid', 'exists:sk_gen_unborns,id'");
})->with([
    'unsized' => ['varchar(255)', 'ulid'],
    'sized for a uuid' => ['char(36)', 'uuid'],
]);

it('lists only the users the actor may see for a belongsTo:User', function () {
    $dir = bootGeneratorTree();

    Artisan::call('make:sk-domain', gdrelArgs(['name' => 'SkGenOwned', '--fields' => 'subject:string', '--relations' => 'belongsTo:User']));

    expect(file_get_contents($dir.'/app/Http/Controllers/Admin/SkGenOwnedController.php'))
        ->toContain('UserDatatableQuery::applyVisibilityScope(\\App\\Models\\User::query(), request()->user())')
        ->toContain("label: 'full_name'");
});

it('adds no foreign key to an existing table that lacks it', function () {
    gdrelOwners();
    $dir = bootGeneratorTree();

    expect(Artisan::call('make:sk-domain', gdrelArgs(['name' => 'SkGenOld', '--fields' => null, '--from-table' => 'sk_gen_remark_owners', '--relations' => 'belongsTo:Owner'])))->toBe(0)
        ->and(file_get_contents($dir.'/app/Models/SkGenOld.php'))->toContain('function owner()')->not->toContain('owner_id');
});

it('refuses a password_confirmation field next to a password', function () {
    $dir = bootGeneratorTree();

    expect(Artisan::call('make:sk-domain', gdrelArgs(['name' => 'SkGenTwice', '--fields' => 'password:string,password_confirmation:string'])))->toBe(1)
        ->and(Artisan::output())->toContain('would be stored as plain text')
        ->and(file_exists($dir.'/app/Models/SkGenTwice.php'))->toBeFalse();

    Schema::create('sk_gen_twices', function (Blueprint $table) {
        $table->id();
        $table->string('password');
        $table->string('password_confirmation');
        $table->timestamps();
    });

    expect(Artisan::call('make:sk-domain', gdrelArgs(['name' => 'SkGenTwice', '--fields' => null, '--from-table' => 'sk_gen_twices'])))->toBe(1)
        ->and(file_exists($dir.'/app/Models/SkGenTwice.php'))->toBeFalse();
});

it('adds no relation method twice when the command runs again', function () {
    $dir = bootGeneratorTree();
    $args = gdrelArgs(['name' => 'SkGenTwice', '--fields' => 'subject:string', '--relations' => 'belongsTo:Owner,hasMany:Line,morphTo:payable']);

    Artisan::call('make:sk-domain', $args);
    $first = file_get_contents($dir.'/app/Models/SkGenTwice.php');
    expect(Artisan::call('make:sk-domain', $args))->toBe(0)
        ->and(file_get_contents($dir.'/app/Models/SkGenTwice.php'))->toBe($first);
});

it('stores a password hashed and asks for it twice', function () {
    $dir = gftModule(gdrelArgs(['name' => 'SkGenLogin', '--fields' => 'title:string,password:string']));
    $form = file_get_contents($dir.'/resources/js/pages/Admin/SkGenLogins/components/SkGenLoginForm.vue');
    $stored = fn (): string => DB::table('sk_gen_logins')->value('password');

    // The form has an input for everything the request asks for.
    expect($form)->toContain("FB.password().key('password')")->toContain("FB.password().key('password_confirmation')");

    $this->from('/form')->post('/sk_gen_logins', ['title' => 'A', 'password' => 'long-enough-1', 'password_confirmation' => 'long-enough-1'])->assertSessionHasNoErrors();
    expect(Hash::check('long-enough-1', $stored()))->toBeTrue();

    // Empty on edit means unchanged. A hash with more rounds than configured must not stop the save.
    $strong = password_hash('kept-password', PASSWORD_BCRYPT, ['cost' => 6]);
    DB::table('sk_gen_logins')->update(['password' => $strong]);
    config()->set('hashing.bcrypt.rounds', 4);
    Hash::forgetDrivers();
    $this->put('/sk_gen_logins/1', ['title' => 'B', 'password' => '', 'password_confirmation' => ''])->assertSessionHasNoErrors();
    $this->putJson('/api/sk_gen_logins/1', ['title' => 'C'])->assertOk();
    expect($stored())->toBe($strong)->and(SkGenLogin::query()->sole()->title)->toBe('C');

    $this->put('/sk_gen_logins/1', ['title' => 'C', 'password' => 'another-one-2', 'password_confirmation' => 'another-one-2'])->assertSessionHasNoErrors();
    expect(Hash::check('another-one-2', $stored()))->toBeTrue();
});

it('gives the short type names their real column', function () {
    $dir = bootGeneratorTree();

    Artisan::call('make:sk-domain', gdrelArgs(['name' => 'SkGenAlias', '--fields' => 'qty:int,paid:bool,rate:double']));

    expect(file_get_contents(glob($dir.'/database/migrations/*.php')[0]))
        ->toContain("integer('qty')")->toContain("boolean('paid')")->toContain("float('rate')");
});
