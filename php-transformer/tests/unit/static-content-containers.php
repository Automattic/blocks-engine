<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPress\BlockValidityValidator;

$assertions = 0;
$failures = array();
$assert = static function (bool $condition, string $label) use (&$assertions, &$failures): void {
    ++$assertions;
    if ( ! $condition ) {
        $failures[] = $label;
    }
};
$transform = static fn (string $html): array => (new HtmlTransformer())->transform($html)->toArray();

$result = $transform((string) file_get_contents(dirname(__DIR__) . '/fixtures/static-content-containers.html'));
$markup = (string) ($result['serialized_blocks'] ?? '');
$assert(2 === substr_count($markup, '<!-- wp:heading') && str_contains($markup, 'Community services') && str_contains($markup, 'Contact the team'), 'Static content container headings survive as native heading blocks.');
$assert(2 === substr_count($markup, '<!-- wp:paragraph') && str_contains($markup, 'Practical help for local families.') && str_contains($markup, 'We welcome your questions.'), 'Static content container body text survives as editable paragraphs.');
$assert(str_contains($markup, '<!-- wp:list ') && 2 === substr_count($markup, '<!-- wp:list-item'), 'Nested list items retain their native list structure.');
$assert(str_contains($markup, '<!-- wp:group {"className":"page-content"} -->') && ! str_contains($markup, '<content'), 'A content element lowers to a native group carrying its class, not a retained source tag.');
$assert(array() === ($result['fallbacks'] ?? array()) && ! str_contains($markup, '<!-- wp:html'), 'Static source containers require no unsupported or raw HTML fallback.');
$assert('pass' === ((new BlockValidityValidator())->validateBlocks($result['blocks'] ?? array())['status'] ?? ''), 'Retained content serializes as valid editable blocks.');

// The obsolete Shadow DOM v0 elements `content` and `shadow` are ordinary
// unknown elements to the HTML parser, so they convert like any other unknown
// container (#8899): same blocks, same fallbacks, no non-core wrapper.
foreach (array(
    'text child' => '<X>Welcome</X>',
    'repeated block children' => '<X><div><p>Welcome</p></div><div><p>Two</p></div></X>',
    'classed and named host' => '<X class="kv-page" name="page-home"><div class="x"><p>Welcome</p></div></X>',
    'repeated text children' => '<X><div>One</div><div>Two</div></X>',
    'legacy select attribute' => '<X select=".selected"><div><p>Fallback content</p></div></X>',
    'nonstructural child' => '<X><span>Inline label</span></X>',
    'host runtime directive' => '<X data-wp-interactive="sample"><div><h1>Runtime heading</h1></div></X>',
    'descendant runtime directive' => '<X><div><p data-wp-text="state.title">Runtime text</p></div></X>',
    'host event handler' => '<X onclick="activate()"><div><p>Runtime text</p></div></X>',
    'descendant event handler' => '<X><div><p onclick="activate()">Runtime text</p></div></X>',
    'unsupported descendant' => '<X><div><h1>Heading</h1><embed src="plugin"></div></X>',
    'script descendant' => '<X><div><script>alert(1)</script><h1>Heading</h1></div></X>',
) as $label => $source) {
    $page = static fn (string $tag): array => $transform('<!DOCTYPE html><html><head></head><body>' . str_replace(array( '<X', '</X>' ), array( '<' . $tag, '</' . $tag . '>' ), $source) . '</body></html>');
    $unknown = $page('foo');
    foreach (array( 'content', 'shadow' ) as $tag) {
        $obsolete = $page($tag);
        $assert(($unknown['serialized_blocks'] ?? null) === ($obsolete['serialized_blocks'] ?? null), $label . ': ' . $tag . ' converts to the same blocks as an unknown element.');
        $assert(array_column($unknown['fallbacks'] ?? array(), 'diagnostic_code') === array_column($obsolete['fallbacks'] ?? array(), 'diagnostic_code'), $label . ': ' . $tag . ' reports the same fallbacks as an unknown element.');
    }
}

foreach (array(
    'text child' => array( '<content>Welcome</content>', array( 'Welcome' ) ),
    'repeated block children' => array( '<content><div><p>Welcome</p></div><div><p>Two</p></div></content>', array( 'Welcome', 'Two' ) ),
    'classed and named host' => array( '<content class="kv-page" name="page-home"><div class="x"><p>Welcome</p></div></content>', array( 'Welcome' ) ),
) as $label => [$source, $texts]) {
    $converted = $transform('<!DOCTYPE html><html><head></head><body>' . $source . '</body></html>');
    $serialized = (string) ($converted['serialized_blocks'] ?? '');
    preg_match_all('/<!-- wp:([a-z0-9\/-]+)/', $serialized, $names);
    $assert(array() !== $names[1] && array() === array_filter($names[1], static fn (string $name): bool => str_contains($name, '/')), $label . ': content lowers to core blocks only, with no layout-shell or other non-core wrapper.');
    $assert(substr_count($serialized, '<!-- wp:paragraph') === count($texts) && array() === array_filter($texts, static fn (string $text): bool => ! str_contains($serialized, $text)), $label . ': every text run survives as a paragraph.');
}

// An unrecognized element with no runtime ownership is a generic container
// (#2181): its content lowers to native blocks rather than being dropped.
$unrecognized = $transform('<pagebody><div><h1>Unknown component</h1></div></pagebody>');
$assert(array() === ($unrecognized['fallbacks'] ?? array()) && str_contains((string) ($unrecognized['serialized_blocks'] ?? ''), '<!-- wp:heading'), 'unrecognized element content lowers to native blocks without a fallback.');

foreach (array('progress', 'meter', 'slot', 'applet') as $tag) {
    $guarded = $transform('<' . $tag . '><div><h1>Semantic fallback</h1></div></' . $tag . '>');
    $assert(! str_contains((string) ($guarded['serialized_blocks'] ?? ''), '<!-- wp:heading'), $tag . ' is not reinterpreted as a transparent source container.');
}

if ($failures) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo 'Static content containers: ' . $assertions . " passed\n";
