<?php

/*
| Raw-text elements hold their content as one unparsed node. Unwrapping the
| element used to keep that node, so its markup came out live.
*/

use Lvntr\StarterKit\Support\HtmlSanitizer;

it('does not bring markup back out of a raw-text element', function (string $html): void {
    expect(HtmlSanitizer::clean('<p>Hi</p>'.$html))->toBe('<p>Hi</p>');
})->with([
    '<xmp><img src=x onerror=alert(1)></xmp>',
    '<noembed><img src=x onerror=alert(1)></noembed>',
    '<noframes><img src=x onerror=alert(1)></noframes>',
    '<noembed><noframes><xmp><img src=x onerror=alert(1)></xmp></noframes></noembed>',
    '<!-- <img src=x onerror=alert(1)> -->',
]);

it('keeps escaped markup as text', function (): void {
    expect(HtmlSanitizer::clean('<p>a &lt;b&gt; &amp; c</p>'))->toBe('<p>a &lt;b&gt; &amp; c</p>');
});
