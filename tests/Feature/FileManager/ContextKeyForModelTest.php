<?php

use Illuminate\Database\Eloquent\Model;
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
