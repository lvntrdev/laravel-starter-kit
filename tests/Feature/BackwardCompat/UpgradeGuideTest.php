<?php

it('keeps upgrade sections in the same order in both languages', function () {
    $versions = static function (string $file): array {
        preg_match_all('/^## (v?\d+\.\d+\.(?:\d+|x)(?: → v?\d+\.\d+\.\d+)?)/m', file_get_contents($file), $matches);

        return $matches[1];
    };

    $docs = dirname(__DIR__, 3).'/docs/';
    expect($versions($docs.'UPGRADE.tr.md'))->toBe($versions($docs.'UPGRADE.md'));
});

it('links each changelog to its own upgrade guide and existing headings', function (string $changelog, string $guide) {
    $root = dirname(__DIR__, 3).'/';
    $content = file_get_contents($root.dirname($changelog).'/'.$guide);
    preg_match_all('/^#{2,6} (.+)$/m', $content, $headings);
    $anchors = array_map(static fn (string $heading): string => str_replace(
        ' ', '-', preg_replace('/[^\p{L}\p{N} _-]/u', '', mb_strtolower(trim($heading)))
    ), $headings[1]);

    preg_match_all('~\]\((?:\./)?((?:docs/)?UPGRADE(?:\.tr)?\.md)(?:#([^)]+))?\)~', file_get_contents($root.$changelog), $links, PREG_SET_ORDER);
    expect($links)->not->toBeEmpty();
    foreach ($links as $link) {
        expect($link[1])->toBe($guide);
        if (isset($link[2])) {
            expect($anchors)->toContain($link[2]);
        }
    }
})->with([
    ['CHANGELOG.md', 'docs/UPGRADE.md'],
    ['docs/CHANGELOG.md', 'UPGRADE.md'],
    ['docs/CHANGELOG.tr.md', 'UPGRADE.tr.md'],
]);
