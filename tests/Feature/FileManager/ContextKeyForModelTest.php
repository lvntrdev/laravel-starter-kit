<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Lvntr\StarterKit\Domain\FileManager\Support\ContextRegistry;

/*
| A multi-word owner has one context key, whether or not get() already ran in
| this request. It used to be null until then, so media was written under
| `work_order/` and read back from `workorder/`.
*/

if (! class_exists('App\\Models\\SkProbeWorkOrder')) {
    eval('namespace App\\Models; class SkProbeWorkOrder extends \\'.Model::class.' {}');
}

it('resolves the key of a multi-word model without a prior get()', function (): void {
    $class = 'App\\Models\\SkProbeWorkOrder';

    expect((new ContextRegistry)->keyForModel($class))->toBe('sk_probe_work_order');

    $warm = new ContextRegistry;
    $warm->get('sk_probe_work_order');

    expect($warm->keyForModel($class))->toBe('sk_probe_work_order')
        ->and($warm->keyForModel('Vendor\\Package\\Thing'))->toBeNull();
});

it('reaches a registered model under its registered key only', function (string $registered, string $other): void {
    $class = 'App\\Models\\SkProbeWorkOrder';
    Relation::morphMap(['probe_alias' => $class]);

    $registry = new ContextRegistry;
    $registry->register($registered, [
        'model' => $class,
        'path' => 'orders/{id}',
        'resolve' => fn (?string $id) => null,
        'authorize' => fn (): bool => false,
    ]);

    expect($registry->has($registered))->toBeTrue()
        ->and($registry->has($other))->toBeFalse()
        ->and(fn () => $registry->get($other))->toThrow(InvalidArgumentException::class);
})->with([
    'another case' => ['sk_probe_work_order', 'SK_PROBE_WORK_ORDER'],
    'the class name' => ['sk_probe_work_order', 'SkProbeWorkOrder'],
    'the default key' => ['orders', 'sk_probe_work_order'],
    'a morph alias' => ['sk_probe_work_order', 'probe_alias'],
]);

it('drops a default context resolved before the model was registered', function (): void {
    $class = 'App\\Models\\SkProbeWorkOrder';
    $registry = new ContextRegistry;
    $registry->get('sk_probe_work_order');

    // Another spelling of the class name, as a config file may hold it.
    $registry->register('orders', [
        'model' => '\\app\\models\\SkProbeWorkOrder',
        'path' => 'orders/{id}',
        'resolve' => fn (?string $id) => null,
        'authorize' => fn (): bool => false,
    ]);

    expect($registry->has('sk_probe_work_order'))->toBeFalse()
        ->and($registry->keyForModel($class))->toBe('orders')
        ->and($registry->has('global'))->toBeTrue();
});

afterEach(fn () => Relation::morphMap([], false));
