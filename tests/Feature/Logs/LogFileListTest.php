<?php

use Illuminate\Http\Request;
use Lvntr\StarterKit\Domain\Logs\Queries\LogFileQuery;

/** The parameters the table sends: `filter[search]` and `sort=-column`. */
it('searches and sorts the file list with the parameters of the table', function (): void {
    $dir = storage_path('logs');
    is_dir($dir) || mkdir($dir, 0777, true);
    $files = ['sk-list-a.log' => 30, 'sk-list-b.log' => 10, 'other-list.log' => 20];

    foreach ($files as $name => $size) {
        file_put_contents("{$dir}/{$name}", str_repeat('x', $size));
    }

    $names = function (array $query): array {
        app()->instance('request', Request::create('/logs', 'GET', $query));

        return array_column((new LogFileQuery)->response()->toResponse(request())->getData(true)['data']['data'], 'name');
    };

    try {
        expect($names(['filter' => ['search' => 'SK-list'], 'sort' => 'size_bytes']))->toBe(['sk-list-b.log', 'sk-list-a.log'])
            ->and($names(['filter' => ['search' => 'sk-list'], 'sort' => '-size_bytes']))->toBe(['sk-list-a.log', 'sk-list-b.log'])
            ->and($names(['search' => 'other-list']))->toBe(['other-list.log'])
            ->and($names(['filter' => ['search' => ['x']]]))->toContain('other-list.log');
    } finally {
        array_map(fn (string $name) => @unlink("{$dir}/{$name}"), array_keys($files));
    }
});
