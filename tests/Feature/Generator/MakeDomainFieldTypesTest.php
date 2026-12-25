<?php

/*
|--------------------------------------------------------------------------
| MakeDomainCommand — translatable and media fields
|--------------------------------------------------------------------------
|
| The generated module is loaded and driven over HTTP against SQLite: its own
| migration, requests, actions, resource, query and controllers.
|
| Generated classes stay loaded for the rest of the process, so a module name
| always goes with the same options (see gftModule()).
|
| bootGeneratorTree() lives in MakeDomainCommandTest.php, so run the directory
| (tests/Feature/Generator), not this file alone.
|
*/

use App\Domain\SkGenField\Post\Events\PostUpdated;
use App\Domain\SkGenTyped\Events\SkGenTypedUpdated;
use App\Models\SkGenArticle;
use App\Models\SkGenField\Post;
use App\Models\SkGenTyped;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Lvntr\StarterKit\Rules\MediaItem;
use Lvntr\StarterKit\Support\ContentLocales;
use Lvntr\StarterKit\Tests\Stubs\TestMedia;
use Spatie\Activitylog\ActivitylogServiceProvider;
use Spatie\MediaLibrary\MediaCollections\Events\MediaHasBeenAddedEvent;
use Spatie\MediaLibrary\MediaLibraryServiceProvider;
use Spatie\QueryBuilder\QueryBuilderServiceProvider;
use Spatie\Translatable\TranslatableServiceProvider;

const GFT_POSTS = '/sk_gen_field_posts';
const GFT_ARTICLES = '/sk_gen_articles';

afterEach(function () {
    if (isset($this->generatorAutoloader)) {
        spl_autoload_unregister($this->generatorAutoloader);
    }

    if (isset($this->generatorTree)) {
        (new Filesystem)->deleteDirectory($this->generatorTree);
    }
});

/** @return array<string, mixed> */
function gftArgs(array $extra = []): array
{
    return $extra + [
        'name' => 'SkGenField/Post',
        '--fields' => 'title:translatable,views:integer,gallery:media',
        '--id-type' => 'uuid',
        '--admin' => true,
        '--api' => true,
        '--events' => true,
        '--no-soft-deletes' => true,
        '--vue' => 'full',
        '--vue-fields' => true,
        '--with' => 'factory,export',
        '--relations' => 'hasMany:Comment',
        '--no-interaction' => true,
    ];
}

/** The smallest module with the new types: top-level, integer key, no events, no Resource. */
function gftArticleArgs(): array
{
    return gftArgs([
        'name' => 'SkGenArticle',
        '--id-type' => 'id',
        '--events' => false,
        '--no-events' => true,
        '--vue' => 'none',
        '--with' => null,
        '--relations' => null,
    ]);
}

/** Generate a module and run it: tables, disk, routes and an autoloader over the tree. */
function gftModule(array $args): string
{
    $dir = bootGeneratorTree();
    expect(Artisan::call('make:sk-domain', $args))->toBe(0);

    config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
    config()->set('app.display_timezone', 'UTC');
    config()->set('app.languages', ['en' => 'English', 'tr' => 'Türkçe']);
    config()->set('app.default_locale', 'en');
    config()->set('media-library.disk_name', 'public');
    config()->set('media-library.media_model', TestMedia::class); // before the provider boots: it observes this class
    ContentLocales::flush();
    Storage::fake('public');

    foreach ([MediaLibraryServiceProvider::class, QueryBuilderServiceProvider::class, TranslatableServiceProvider::class, ActivitylogServiceProvider::class] as $provider) {
        app()->register($provider);
    }

    $root = dirname(__DIR__, 3);
    (require $root.'/database/migrations/2026_03_08_205445_create_media_table.php')->up();
    Schema::table('media', function (Blueprint $table) {
        $table->string('folder_id')->nullable();
        $table->softDeletes();
    });

    foreach (glob($dir.'/database/migrations/*.php') as $migration) {
        (require $migration)->up();
    }

    require_once $root.'/stubs/app/Http/Controllers/Controller.php';
    require_once $root.'/stubs/app/Http/Responses/DatatableQueryBuilder.php';

    test()->generatorAutoloader = function (string $class) use ($dir): void {
        $path = $dir.'/'.str_replace(['App\\', 'Database\\Factories\\', '\\'], ['app/', 'database/factories/', '/'], $class).'.php';

        if (str_contains($class, 'SkGen') && is_file($path)) {
            require $path;
        }
    };
    spl_autoload_register(test()->generatorAutoloader);

    Route::middleware('web')->group(glob($dir.'/routes/web/*.php')[0]);
    Route::prefix('api')->name('api.')->middleware(SubstituteBindings::class)->group(glob($dir.'/routes/api/*.php')[0]);
    Route::getRoutes()->refreshNameLookups();

    return $dir;
}

function gftPdf(string $name = 'report.pdf', int $kilobytes = 10): UploadedFile
{
    return UploadedFile::fake()->create($name, $kilobytes, 'application/pdf');
}

/** A post with one Turkish text and the given files, made through the generated API. */
function gftPost(array $data = []): Post
{
    $id = test()->post('/api'.GFT_POSTS, $data + [
        'title' => ['en' => 'Hello', 'tr' => 'Merhaba'],
        'views' => 3,
    ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

    return Post::query()->findOrFail($id);
}

/** @return list<string> client names of the attached files, read fresh from the database */
function gftFiles(Post $post): array
{
    return array_column($post->fresh()->getMediaForForm('gallery'), 'name');
}

// ── Create, in both shapes of module ───────────────────────────────────────

it('creates a record with texts and files through the panel and the API', function (array $args, string $uri, string $table, string $model) {
    gftModule($args);

    // As the browser sends it: every language, the empty one as an empty string.
    $payload = fn (string $title) => ['title' => ['en' => $title, 'tr' => ''], 'views' => '3', 'gallery' => [gftPdf('a.pdf'), gftPdf('a.pdf')]];

    $this->from('/form')->post($uri, $payload('Panel'))->assertRedirect('/form')->assertSessionHasNoErrors();
    $api = $this->post('/api'.$uri, $payload('Api'), ['Accept' => 'application/json'])->assertCreated();

    $panel = $model::query()->where('title->en', 'Panel')->sole();

    expect(DB::table($table)->count())->toBe(2)
        ->and($panel->getTranslations('title'))->toBe(['en' => 'Panel'])
        ->and($panel->views)->toBe(3)
        ->and($panel->media()->where('collection_name', 'gallery')->count())->toBe(2)
        ->and($panel->media->every(fn ($media) => Storage::disk('public')->exists($media->getPathRelativeToRoot())))->toBeTrue()
        ->and($api->json('data.title.en'))->toBe('Api')
        ->and($api->json('data.gallery_media.*.name'))->toBe(['a.pdf', 'a.pdf'])
        ->and($api->json('data'))->not->toHaveKeys(['media', 'gallery']);

    // The primary language is required, on both sides.
    $this->from('/form')->post($uri, ['title' => ['tr' => 'Yalnız'], 'views' => 1])->assertSessionHasErrors('title.en');
    $this->postJson('/api'.$uri, ['views' => 1])->assertUnprocessable()->assertJsonValidationErrors('title.en');
    expect(DB::table($table)->count())->toBe(2);
})->with([
    'nested, uuid, relations' => [fn () => gftArgs(), GFT_POSTS, 'sk_gen_field_posts', Post::class],
    'top-level, integer key' => [fn () => gftArticleArgs(), GFT_ARTICLES, 'sk_gen_articles', SkGenArticle::class],
]);

it('stores the record without files when none are sent', function () {
    gftModule(gftArgs());

    expect(gftFiles(gftPost()))->toBe([])
        ->and(gftFiles(gftPost(['gallery' => null])))->toBe([]);
});

it('leaves no record behind when a file cannot be stored', function () {
    gftModule(gftArgs());
    config()->set('media-library.disk_name', 'missing');

    $this->post('/api'.GFT_POSTS, ['title' => ['en' => 'Hello'], 'views' => 1, 'gallery' => [gftPdf()]], ['Accept' => 'application/json'])
        ->assertServerError();

    expect(DB::table('sk_gen_field_posts')->count())->toBe(0);
});

it('keeps the old text and file when an update cannot store its new file', function () {
    gftModule(gftArgs());
    $post = gftPost(['gallery' => [gftPdf('old.pdf')]]);
    $path = $post->getFirstMedia('gallery')->getPathRelativeToRoot();
    config()->set('media-library.disk_name', 'missing');

    $this->put('/api'.GFT_POSTS."/{$post->id}", ['title' => ['en' => 'New'], 'gallery' => [gftPdf('new.pdf')]], ['Accept' => 'application/json'])
        ->assertServerError();

    expect($post->fresh()->getTranslation('title', 'en'))->toBe('Hello')
        ->and(gftFiles($post))->toBe(['old.pdf']);
    Storage::disk('public')->assertExists($path);
});

it('removes the files a failed save already stored, and nothing else', function (string $method) {
    gftModule(gftArgs());
    $post = gftPost(['gallery' => [gftPdf('old.pdf')]]);
    $stored = Storage::disk('public')->allFiles();
    // The first upload is stored, then the second one fails.
    $added = 0;
    TestMedia::creating(function () use (&$added): void {
        throw_if(++$added === 2, RuntimeException::class, 'storage is full');
    });

    $uri = '/api'.GFT_POSTS.($method === 'put' ? "/{$post->id}" : '');
    $this->{$method}($uri, ['title' => ['en' => 'New'], 'views' => 1, 'gallery' => [gftPdf('a.pdf'), gftPdf('b.pdf')]], ['Accept' => 'application/json'])
        ->assertServerError();

    expect($added)->toBe(2)
        ->and(Storage::disk('public')->allFiles())->toBe($stored)
        ->and(gftFiles($post))->toBe(['old.pdf'])
        ->and(DB::table('sk_gen_field_posts')->count())->toBe(1);
})->with(['post', 'put']);

it('removes the new file when something fails after it was stored, also inside an outer transaction', function () {
    gftModule(gftArgs());
    $post = gftPost(['gallery' => [gftPdf('old.pdf')]]);
    $stored = Storage::disk('public')->allFiles();
    $seen = [];
    Event::listen(MediaHasBeenAddedEvent::class, function () use (&$seen): void {
        $seen = Storage::disk('public')->allFiles();
        throw new RuntimeException('listener failed');
    });

    $save = fn () => DB::transaction(fn () => $post->syncMediaCollection('gallery', [gftPdf('new.pdf')]));
    expect(fn () => DB::transaction($save))->toThrow(RuntimeException::class, 'listener failed');

    expect($seen)->toHaveCount(count($stored) + 1)
        ->and(Storage::disk('public')->allFiles())->toBe($stored)
        ->and(gftFiles($post))->toBe(['old.pdf']);
});

it('returns the files of a module without a Resource', function () {
    gftModule(gftArticleArgs());
    $id = $this->post('/api'.GFT_ARTICLES, ['title' => ['en' => 'Hello'], 'views' => 1, 'gallery' => [gftPdf()]])->json('data.id');

    $data = $this->getJson(GFT_ARTICLES."/{$id}/data")->assertOk();

    expect($data->json('data.gallery_media.*.name'))->toBe(['report.pdf'])
        ->and($data->json('data'))->not->toHaveKey('media');
});

// ── Translatable: update ───────────────────────────────────────────────────

it('keeps a language that is not sent, and every field an API update leaves out', function () {
    gftModule(gftArgs());
    $post = gftPost(['gallery' => [gftPdf()]]);
    $uri = '/api'.GFT_POSTS."/{$post->id}";

    $answer = $this->putJson($uri, ['title' => ['tr' => 'Selam']])->assertOk();
    expect($answer->json('data.title'))->toBe(['en' => 'Hello', 'tr' => 'Selam'])
        ->and($answer->json('data.gallery_media.*.name'))->toBe(['report.pdf']);

    $this->putJson($uri, ['views' => 9])->assertOk();
    expect($post->fresh()->getTranslations('title'))->toBe(['en' => 'Hello', 'tr' => 'Selam'])
        ->and($post->fresh()->views)->toBe(9)
        ->and(gftFiles($post))->toBe(['report.pdf']);

    $this->putJson($uri, ['title' => ['en' => '']])->assertUnprocessable()->assertJsonValidationErrors('title.en');
    $this->putJson($uri, ['title' => 'Hello'])->assertUnprocessable()->assertJsonValidationErrors('title');
});

it('reports a changed text and nothing for an unchanged save', function (array $sent, ?array $changed) {
    gftModule(gftArgs());
    $post = gftPost(['title' => ['en' => 'Hello', 'tr' => 'Merhaba']]);
    // Key order as MySQL may return it.
    DB::table('sk_gen_field_posts')->update(['title' => json_encode(['tr' => 'Merhaba', 'de' => null, 'en' => 'Hello'])]);
    Event::fake([PostUpdated::class]);

    $this->put(GFT_POSTS."/{$post->id}", ['title' => $sent, 'views' => '3'])->assertSessionHasNoErrors();

    $changed === null
        ? Event::assertNotDispatched(PostUpdated::class)
        : Event::assertDispatched(PostUpdated::class, fn (PostUpdated $event) => $event->changedFields === $changed);
})->with([
    'same texts' => [['en' => 'Hello', 'tr' => 'Merhaba'], null],
    'an empty text that was never there' => [['en' => 'Hello', 'tr' => 'Merhaba', 'de' => ''], null],
    'one language not sent' => [['en' => 'Hello'], null],
    'a new text' => [['en' => 'Hello', 'tr' => 'Selam'], ['title']],
    'a cleared text' => [['en' => 'Hello', 'tr' => ''], ['title']],
]);

// ── Translatable: list ─────────────────────────────────────────────────────

it('searches every language, sorts by the current one and runs no media query', function () {
    gftModule(gftArgs());
    gftPost(['title' => ['en' => 'Apple', 'tr' => 'Zeytin'], 'gallery' => [gftPdf()]]);
    gftPost(['title' => ['en' => 'Pear', 'tr' => 'Armut']]);

    $list = fn (string $query) => test()->getJson(GFT_POSTS."/dt?{$query}")->assertOk();

    expect($list('sort=title_current')->json('data.data.*.title_current'))->toBe(['Apple', 'Pear'])
        ->and($list('filter[search]=armut')->json('data.data.*.title_current'))->toBe(['Pear'])
        ->and($list('filter[search]=apple')->json('data.data.*.title_current'))->toBe(['Apple'])
        ->and($list('filter[search]=nothing')->json('data.data'))->toBe([]);

    app()->setLocale('tr');
    DB::enableQueryLog();
    $response = $list('sort=title_current');
    $queries = implode("\n", array_column(DB::getQueryLog(), 'query'));

    expect($response->json('data.data.*.title_current'))->toBe(['Armut', 'Zeytin'])
        ->and($response->json('data.data.0.title'))->toBe(['en' => 'Pear', 'tr' => 'Armut'])
        ->and($response->json('data.data.0'))->not->toHaveKeys(['gallery', 'gallery_media', 'media'])
        ->and($response->json('data.columns'))->toBe([['key' => 'title_current', 'label' => 'Title'], ['key' => 'views'], ['key' => 'created_at', 'label' => 'sk-common.created_at']])
        ->and($queries)->toContain('sk_gen_field_posts')->not->toContain('"media"');
});

it('sorts by the text the table shows when the panel language has none', function () {
    gftModule(gftArgs());
    gftPost(['title' => ['en' => 'Pear', 'tr' => '']]);
    gftPost(['title' => ['en' => 'Apple', 'tr' => 'Zeytin']]);
    gftPost(['title' => ['en' => 'Melon']]);
    $titles = fn (string $sort) => test()->getJson(GFT_POSTS."/dt?sort={$sort}")->assertOk()->json('data.data.*.title_current');

    app()->setLocale('de'); // a panel language that is no content language
    expect($titles('title_current'))->toBe(['Apple', 'Melon', 'Pear'])
        ->and($titles('-title_current'))->toBe(['Pear', 'Melon', 'Apple']);

    app()->setLocale('tr');
    expect($titles('title_current'))->toBe(['Melon', 'Pear', 'Zeytin']);

    // Neither the panel nor the default language: the next content language, whatever was stored first.
    config()->set('app.languages', ['en' => 'English', 'tr' => 'Türkçe', 'fr' => 'Français']);
    ContentLocales::flush();
    DB::table('sk_gen_field_posts')->where('title->en', 'Melon')->update(['title' => json_encode(['fr' => 'Zebre', 'tr' => 'Badem'])]);
    app()->setLocale('de');
    expect($titles('title_current'))->toBe(['Apple', 'Badem', 'Pear']);
});

it('exports the current language under a readable header', function () {
    gftModule(gftArgs());
    Schema::create('activity_log', function (Blueprint $table) {
        $table->id();
        $table->string('log_name')->nullable();
        $table->text('description');
        $table->nullableMorphs('subject', 'subject');
        $table->string('event')->nullable();
        $table->nullableMorphs('causer', 'causer');
        $table->json('attribute_changes')->nullable();
        $table->json('properties')->nullable();
        $table->timestamps();
    });
    gftPost();
    app()->setLocale('tr');

    $csv = $this->get(GFT_POSTS.'/export')->assertOk()->streamedContent();
    [$header, $row] = array_map(fn (string $line) => str_getcsv($line, ',', '"', ''), explode("\n", $csv));

    expect(array_slice($header, 1, 2))->toBe(['Title', 'Views'])
        ->and(array_slice($row, 1, 2))->toBe(['Merhaba', '3']);
});

// ── Media: update ──────────────────────────────────────────────────────────

it('adds, keeps and removes files, and returns the state after the save', function () {
    gftModule(gftArgs());
    $post = gftPost(['gallery' => [gftPdf('one.pdf'), gftPdf('two.pdf')]]);
    [$one, $two] = $post->getMedia('gallery')->all();
    $body = ['title' => ['en' => 'Hello', 'tr' => 'Merhaba'], 'views' => '3'];

    // Multipart sends the kept id as a string.
    $answer = $this->put('/api'.GFT_POSTS."/{$post->id}", ['gallery' => [(string) $two->id, gftPdf('three.pdf')]], ['Accept' => 'application/json'])->assertOk();
    expect($answer->json('data.gallery_media.*.name'))->toBe(['two.pdf', 'three.pdf'])
        ->and($answer->json('data'))->not->toHaveKey('media')
        ->and(Storage::disk('public')->exists($one->getPathRelativeToRoot()))->toBeFalse()
        ->and(Storage::disk('public')->exists($two->getPathRelativeToRoot()))->toBeTrue();

    // The form reads both keys back.
    $record = $this->getJson(GFT_POSTS."/{$post->id}/data")->assertOk()->json('data.sk_gen_field_post');
    expect($record['gallery'])->toBe(array_column($record['gallery_media'], 'id'))->toHaveCount(2)
        ->and($record['title'])->toBe(['en' => 'Hello', 'tr' => 'Merhaba'])
        ->and($record)->not->toHaveKey('media');

    // Field absent: files stay. Sent empty, as SkForm does for an emptied list: all are removed.
    $this->put(GFT_POSTS."/{$post->id}", $body)->assertSessionHasNoErrors();
    expect(gftFiles($post))->toBe(['two.pdf', 'three.pdf']);

    $this->put(GFT_POSTS."/{$post->id}", $body + ['gallery' => ''])->assertSessionHasNoErrors();
    expect(gftFiles($post))->toBe([])
        ->and(Storage::disk('public')->allFiles())->toBe([]);
});

it('removes every file for null and for an empty array in an API update', function (?array $value) {
    gftModule(gftArgs());
    $post = gftPost(['gallery' => [gftPdf()]]);

    $answer = $this->putJson('/api'.GFT_POSTS."/{$post->id}", ['gallery' => $value])->assertOk();

    expect($answer->json('data.gallery_media'))->toBe([])->and(gftFiles($post))->toBe([]);
})->with(['null' => [null], 'empty array' => [[]]]);

it('ignores the id of a file that belongs to another record', function () {
    gftModule(gftArgs());
    $other = gftPost(['gallery' => [gftPdf('other.pdf')]]);
    $post = gftPost(['gallery' => [gftPdf('mine.pdf')]]);
    $foreign = $other->getFirstMedia('gallery')->id;

    $this->putJson('/api'.GFT_POSTS."/{$post->id}", ['gallery' => [$foreign, $post->getFirstMedia('gallery')->id]])->assertOk();
    $created = gftPost(['gallery' => [$foreign]]);

    expect(gftFiles($post))->toBe(['mine.pdf'])
        ->and(gftFiles($other))->toBe(['other.pdf'])
        ->and(gftFiles($created))->toBe([]);
});

it('loads the files of an API list in one query and never sends the raw relation', function () {
    gftModule(gftArgs());
    gftPost(['gallery' => [gftPdf('one.pdf')]]);
    gftPost(['gallery' => [gftPdf('two.pdf')]]);
    DB::enableQueryLog();

    $response = $this->getJson('/api'.GFT_POSTS)->assertOk();
    $mediaQueries = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql) => str_contains($sql, 'from "media"'));

    expect($mediaQueries)->toHaveCount(1)
        ->and($response->json('data.*.gallery_media.*.name'))->toEqualCanonicalizing(['one.pdf', 'two.pdf'])
        ->and($response->json('data.0'))->not->toHaveKey('media')
        ->and($response->json('meta.total'))->toBe(2)
        ->and($this->getJson('/api'.GFT_POSTS.'/'.$response->json('data.0.id'))->json('data'))
        ->toHaveKey('gallery_media')->not->toHaveKey('media');
});

// ── Media: refused uploads ─────────────────────────────────────────────────

it('refuses files outside the limits and keeps the stored ones', function (Closure $gallery, string $error) {
    gftModule(gftArgs());
    $post = gftPost(['gallery' => [gftPdf('kept.pdf')]]);
    $headers = ['Accept' => 'application/json'];

    $this->put('/api'.GFT_POSTS."/{$post->id}", ['gallery' => $gallery()], $headers)->assertUnprocessable()->assertJsonValidationErrors($error);
    $this->post('/api'.GFT_POSTS, ['title' => ['en' => 'New'], 'views' => 1, 'gallery' => $gallery()], $headers)->assertUnprocessable();
    $this->put(GFT_POSTS."/{$post->id}", ['title' => ['en' => 'New'], 'views' => 1, 'gallery' => $gallery()])->assertSessionHasErrors($error);

    expect(gftFiles($post))->toBe(['kept.pdf'])->and(DB::table('sk_gen_field_posts')->count())->toBe(1);
})->with([
    'svg' => [fn () => [UploadedFile::fake()->create('a.svg', 1, 'image/svg+xml')], 'gallery.0'],
    'oversized' => [fn () => [gftPdf('big.pdf', 10241)], 'gallery.0'],
    'neither id nor file' => [fn () => ['../etc/passwd'], 'gallery.0'],
    'too many' => [fn () => range(1, 21), 'gallery'],
]);

it('checks a media item by content and by name', function (string $name, string $content, bool $passes) {
    $path = tempnam(sys_get_temp_dir(), 'sk-item');
    file_put_contents($path, $content);

    // A real UploadedFile: the fake one reports the type its name suggests.
    $validator = Validator::make(
        ['files' => [new UploadedFile($path, $name, null, null, true)]],
        ['files.*' => [new MediaItem(['jpg', 'png'], 10)]],
    );

    expect($validator->passes())->toBe($passes);
    unlink($path);
})->with(function () {
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
    $svg = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';

    return [
        'png' => ['a.PNG', $png, true],
        'svg named png' => ['a.png', $svg, false],
        'png named html' => ['a.html', $png, false],
        'too large' => ['a.png', $png.str_repeat("\0", 11 * 1024), false],
    ];
});

it('accepts ids as integers and as digits only', function (mixed $value, bool $passes) {
    expect(Validator::make(['files' => [$value]], ['files.*' => [new MediaItem(['jpg'], 10)]])->passes())->toBe($passes);
})->with([[5, true], ['5', true], ['5x', false], [1.5, false], [true, false], [['id' => 5], false]]);

// ── Factory and generated front end ────────────────────────────────────────

it('generates a factory that fills the primary language', function () {
    gftModule(gftArgs());

    expect(Post::factory()->create()->fresh()->getTranslations('title'))->toHaveKeys(['en'])->toHaveCount(1);
});

it('generates the matching type, table column and form fields', function () {
    $dir = gftModule(gftArgs());
    $pages = $dir.'/resources/js/pages/Admin/SkGenField/Posts';

    expect(file_get_contents($dir.'/resources/js/types/sk_gen_field_post.ts'))
        ->toContain('title: Record<string, string>;')
        ->toContain('title_current: string;')
        ->toContain('gallery?: number[];')
        ->toContain('gallery_media?: Array<{ id: number; name: string; url: string; size: number; mime_type: string }>;')
        ->and(file_get_contents($pages.'/Index.vue'))
        ->toContain("DB.column<Post>().key('title_current').label('Title'),")
        ->not->toContain('gallery')
        ->and(preg_replace('/\s+/', '', file_get_contents($pages.'/components/PostForm.vue')))
        ->toContain("FB.translatableText().key('title').label('Title').maxLength(255),")
        ->toContain("FB.fileUpload().key('gallery').label('Gallery').optional().multiple().accept('.jpg,.jpeg,.png,.webp,.pdf').maxFileSize(10240*1024).fileLimit(20).existingMediaKey('gallery_media').deferExistingRemoval(),");
});

// ── Refused names ──────────────────────────────────────────────────────────

it('refuses colliding names before writing anything', function (array $args, string $message) {
    $dir = bootGeneratorTree();
    $before = (new Filesystem)->allFiles($dir);

    expect(Artisan::call('make:sk-domain', gftArgs($args)))->toBe(1)
        ->and(Artisan::output())->toContain($message)
        ->and((new Filesystem)->allFiles($dir))->toEqual($before)
        ->and((new Filesystem)->directories($dir.'/app'))->toBe([$dir.'/app/Models']);
})->with([
    'media named media' => [['--fields' => 'media:media'], "cannot be named 'media'"],
    'text named media next to files' => [['--fields' => 'media:string,gallery:media'], "cannot be named 'media'"],
    'text key taken' => [['--fields' => 'title_current:string,title:translatable'], "'title_current' collides"],
    'files key taken' => [['--fields' => 'gallery:media,gallery_media:json'], "'gallery_media' collides"],
    'dry run' => [['--fields' => 'media:media', '--dry-run' => true], "cannot be named 'media'"],
    'relation named media' => [['--relations' => 'belongsTo:Media'], "A relation cannot be named 'media'"],
]);

it('refuses files on a record whose key does not fit the media table', function (string $driver, string $column, string $idType, int $exit) {
    bootGeneratorTree();
    $default = config('database.default');
    config()->set('database.connections.gft', ['driver' => $driver, 'database' => 'x', 'prefix' => '']);
    config()->set('database.default', 'gft'); // only its driver name is read, nothing connects
    $table = Schema::shouldReceive('hasTable')->with('media');
    $column === '' ? $table->andThrow(new RuntimeException('no database')) : $table->andReturn($column !== 'missing');
    Schema::shouldReceive('getColumnType')->with('media', 'model_id')->andReturn($column);

    $code = Artisan::call('make:sk-domain', gftArgs(['--id-type' => $idType, '--dry-run' => true]));
    $output = Artisan::output();
    config()->set('database.default', $default);

    expect($code)->toBe($exit)
        ->and(str_contains($output, 'needs --id-type=uuid on this database'))->toBe($exit === 1 && $column !== 'missing')
        ->and(str_contains($output, 'The media table does not exist yet'))->toBe($exit === 1 && $column === 'missing')
        ->and(str_contains($output, 'could not be read'))->toBe($column === '');
})->with([
    ['mariadb', 'uuid', 'id', 1], ['mariadb', 'uuid', 'ulid', 1], ['pgsql', 'uuid', 'id', 1],
    'MariaDB before 10.7' => ['mariadb', 'char', 'id', 0],
    'no database' => ['mariadb', '', 'id', 0],
    'media table not migrated yet' => ['pgsql', 'missing', 'id', 1],
    'media table not migrated yet, uuid key' => ['pgsql', 'missing', 'uuid', 0],
    ['mariadb', 'uuid', 'uuid', 0], ['mysql', 'char', 'id', 0],
]);

it('allows the same names on plain fields', function () {
    $dir = bootGeneratorTree();

    expect(Artisan::call('make:sk-domain', gftArgs(['--fields' => 'media:string,title:string,title_current:string'])))->toBe(0)
        ->and(file_get_contents($dir.'/app/Models/SkGenField/Post.php'))->toContain("'media',")->not->toContain('HasMedia');
});

// ── Plain fields ───────────────────────────────────────────────────────────

it('gives plain fields the type the form and the API use', function () {
    gftModule(gftArgs([
        'name' => 'SkGenTyped',
        '--fields' => 'body:text,active:boolean,price:decimal,qty:integer,meta:json,due_at:dateTime',
        '--relations' => null,
    ]));
    $uri = '/sk_gen_typeds';
    $data = ['body' => str_repeat('long ', 200), 'active' => true, 'price' => '25.50', 'qty' => '3', 'meta' => '{"a":1}', 'due_at' => '2026-01-02 10:00:00'];

    $id = $this->postJson('/api'.$uri, $data)->assertCreated()->json('data.id');
    // The toggle of the form is only on for a real true.
    $record = $this->getJson("{$uri}/{$id}/data")->assertOk()->json('data.sk_gen_typed');
    expect($record)->toMatchArray(['active' => true, 'price' => 25.5, 'qty' => 3, 'meta' => '{"a":1}']);

    Event::fake([SkGenTypedUpdated::class]);
    $this->from("{$uri}?page=2")->put("{$uri}/{$id}", array_intersect_key($record, $data))->assertRedirect("{$uri}?page=2")->assertSessionHasNoErrors();
    Event::assertNotDispatched(SkGenTypedUpdated::class);

    $this->putJson("/api{$uri}/{$id}", ['active' => false, 'price' => 26])->assertOk();
    Event::assertDispatched(SkGenTypedUpdated::class, fn (SkGenTypedUpdated $event) => $event->changedFields === ['active', 'price']);

    $this->putJson("/api{$uri}/{$id}", ['meta' => '{broken', 'due_at' => 'soon'])->assertJsonValidationErrors(['meta', 'due_at']);
    expect(SkGenTyped::factory()->create()->fresh()->meta)->toBe('[]');
});

it('accepts an empty value for a nullable column of an existing table', function () {
    Schema::create('sk_gen_sparses', function (Blueprint $table) {
        $table->id();
        $table->string('title');
        $table->string('email')->nullable();
        $table->integer('qty')->nullable();
        $table->boolean('active')->nullable();
        $table->timestamps();
    });
    $dir = gftModule(gftArgs(['name' => 'SkGenSparse', '--fields' => null, '--id-type' => null, '--from-table' => 'sk_gen_sparses', '--relations' => null]));
    $uri = '/sk_gen_sparses';
    $empty = ['email' => null, 'qty' => null, 'active' => null];
    $row = fn (int $id): array => (array) DB::table('sk_gen_sparses')->select('title', 'email', 'qty', 'active')->find($id);

    $id = $this->postJson('/api'.$uri, ['title' => 'Api'])->assertCreated()->json('data.id');
    $this->putJson("/api{$uri}/{$id}", ['title' => 'Renamed'])->assertOk();
    expect($row($id))->toBe(['title' => 'Renamed'] + $empty);

    $this->put("{$uri}/{$id}", ['title' => 'Filled', 'email' => 'a@b.test', 'qty' => '0', 'active' => '0'])->assertSessionHasNoErrors();
    expect($row($id))->toBe(['title' => 'Filled', 'email' => 'a@b.test', 'qty' => 0, 'active' => 0]);

    // A form without the field must not empty the column.
    $this->put("{$uri}/{$id}", ['title' => 'Partial'])->assertSessionHasErrors(['email', 'qty', 'active']);
    $this->put("{$uri}/{$id}", ['title' => 'Cleared'] + $empty)->assertSessionHasNoErrors();
    expect($row($id))->toBe(['title' => 'Cleared'] + $empty);
    $this->putJson("/api{$uri}/{$id}", ['title' => null])->assertJsonValidationErrors('title');

    $this->deleteJson("/api{$uri}/{$id}")->assertSuccessful(); // its event carries the empty email

    expect(file_get_contents($dir.'/resources/js/types/sk_gen_sparse.ts'))->toContain('title: string;')->toContain('qty: number | null;')
        ->and(file_get_contents($dir.'/resources/js/pages/Admin/SkGenSparses/components/SkGenSparseForm.vue'))->toMatch("/key\('qty'\).*\.optional\(\)/")->not->toMatch("/key\('title'\).*\.optional\(\)/");
});

it('reads nullable columns from an existing migration', function () {
    $dir = bootGeneratorTree();
    file_put_contents($dir.'/database/migrations/2026_01_01_000000_create_sk_gen_sparse_reads_table.php', <<<'PHP'
<?php
$table->id();
$table->string('plain')->default('a;b');
$table->string('noted')->comment("it's; empty")->nullable();
$table->string('kept')->nullable(false);
$table->string('hinted')->comment('Use ->nullable() to make this optional');
$table->string('state')->nullable()->default('draft');
$table->decimal('rate', 30, 10);
$table->decimal(
    'weight',
    30,
    10,
);
$table->decimal('price', 8, 2);
$table->unsignedBigInteger('serial');
$table->foreignId('agent_id')
    ->nullable()
    ->constrained();
$table->timestamps();
PHP);

    expect(Artisan::call('make:sk-domain', gftArgs(['name' => 'SkGenSparseRead', '--fields' => null, '--from-migration' => 'create_sk_gen_sparse_reads', '--relations' => 'belongsTo:Agent'])))->toBe(0)
        ->and(file_get_contents($dir.'/app/Domain/SkGenSparseRead/DTOs/SkGenSparseReadDTO.php'))
        ->toContain('public string $plain')->toContain('public ?string $noted')->toContain('public string $kept')->toContain('public ?int $agent_id')->toContain('public string $hinted')
        ->and(file_get_contents($dir.'/app/Models/SkGenSparseRead.php'))->toContain("'price' => 'float'")->not->toContain("'rate' => 'float'")->toContain("'weight'")->not->toContain("'weight' => 'float'")->not->toContain("'serial' => 'integer'")
        ->and(file_get_contents($dir.'/app/Http/Requests/Admin/SkGenSparseRead/StoreSkGenSparseReadRequest.php'))->toContain("'agent_id' => ['nullable', 'integer', 'exists:agents,id']")
        ->toContain("'state' => ['present', 'nullable', 'string', 'max:255']")->toContain("'noted' => ['nullable', 'string', 'max:255']");
});

/*
 * The fixture holds the output from before the two types existed. After a
 * deliberate change to the generator, update it together with that change.
 */
it('generates the same files as before for a domain with plain fields', function () {
    $dir = bootGeneratorTree();
    $seeded = ['app/Providers/DomainServiceProvider.php', 'config/permission-resources.php', 'resources/js/types/index.ts'];

    foreach ($seeded as $file) {
        (new Filesystem)->ensureDirectoryExists(dirname("{$dir}/{$file}"));
        copy(dirname(__DIR__, 3)."/stubs/{$file}", "{$dir}/{$file}");
    }

    Artisan::call('make:sk-domain', gftArgs([
        'name' => 'Shop/Order',
        '--fields' => 'name:string,email:string,password:string,qty:integer,price:decimal,paid:boolean,note:text,meta:json,due_at:dateTime,order_number:string',
        '--no-soft-deletes' => false,
        '--soft-deletes' => true,
        '--with' => 'policy,factory,seeder,test,permissions,export',
        '--relations' => 'hasMany:Line,belongsTo:Owner',
    ]));

    $files = collect((new Filesystem)->allFiles($dir))
        ->mapWithKeys(fn (SplFileInfo $file) => [Str::after($file->getPathname(), $dir.'/') => rtrim(file_get_contents($file->getPathname()), "\n")])
        ->except(['composer.json', ...$seeded])
        ->mapWithKeys(fn (string $content, string $path) => [preg_replace('/\d{4}_\d{2}_\d{2}_\d{6}/', 'TS', $path) => $content])
        ->sortKeys(SORT_STRING)
        ->map(fn (string $content, string $path) => "=== {$path}\n{$content}\n")
        ->implode('');

    expect($files)->toBe(file_get_contents(dirname(__DIR__, 2).'/fixtures/make-sk-domain-plain-fields.txt'));
});
