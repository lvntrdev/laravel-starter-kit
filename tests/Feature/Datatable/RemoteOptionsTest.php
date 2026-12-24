<?php

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Lvntr\StarterKit\Http\Responses\RemoteOptions;

class RemoteOptionsTestUser extends Model
{
    protected $table = 'users';

    protected $guarded = [];
}

function remoteOptions(array $input, ?Builder $query = null, string|Closure $label = 'name'): array
{
    request()->replace($input);

    return RemoteOptions::from(
        $query ?? RemoteOptionsTestUser::query()->orderBy('id'),
        search: ['name', 'email'],
        label: $label,
    );
}

beforeEach(function (): void {
    foreach (['Ada', 'Bora', 'Cem'] as $name) {
        RemoteOptionsTestUser::query()->create([
            'name' => $name,
            'email' => strtolower($name).'@example.com',
            'password' => 'x',
        ]);
    }
});

it('searches every given column and honours the limit', function (): void {
    expect(remoteOptions(['q' => 'bora@']))->toBe([['label' => 'Bora', 'value' => 2]])
        ->and(remoteOptions(['q' => 'example', 'limit' => 2]))->toHaveCount(2)
        ->and(remoteOptions([]))->toHaveCount(3);
});

it('searches for the word "0" instead of ignoring it', function (): void {
    expect(remoteOptions(['q' => '0']))->toBe([])
        ->and(remoteOptions(['q' => 'ada 0']))->toBe([]);
});

it('labels the selected ids and composes labels from a callback', function (): void {
    $label = fn (RemoteOptionsTestUser $user): string => "{$user->name} <{$user->email}>";

    expect(remoteOptions(['ids' => ['3', '999']], label: $label))
        ->toBe([['label' => 'Cem <cem@example.com>', 'value' => 3]]);
});

it('never leaves the caller scope, even when it ends in an ungrouped orWhere', function (): void {
    $scoped = fn (): Builder => RemoteOptionsTestUser::query()->where('name', 'Ada')->orWhere('name', 'Bora');

    expect(remoteOptions(['ids' => ['3']], $scoped()))->toBe([])
        ->and(remoteOptions(['ids' => ['2']], $scoped()))->toBe([['label' => 'Bora', 'value' => 2]])
        ->and(remoteOptions(['q' => 'cem'], $scoped()))->toBe([])
        ->and(remoteOptions(['q' => 'bora'], $scoped()))->toBe([['label' => 'Bora', 'value' => 2]]);
});

it('refuses oversized input', function (array $input): void {
    remoteOptions($input);
})->with([
    'limit' => [['limit' => 51]],
    'ids' => [['ids' => array_map(strval(...), range(1, 101))]],
    'nested ids' => [['ids' => [['1']]]],
    'q' => [['q' => str_repeat('a', 101)]],
])->throws(ValidationException::class);
