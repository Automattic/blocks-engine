<?php
declare(strict_types=1);

/**
 * An empty href-less named <a> is a fragment target, not an unsupported
 * element. Its identifier must survive as a Gutenberg HTML anchor so
 * same-page hash links keep a destination.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPress\BlockValidityValidator;

$failures = 0;
$passes   = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures, &$passes): void {
    if ( $condition ) {
        ++$passes;
        return;
    }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ( '' !== $detail ? ' - ' . $detail : '' ) . PHP_EOL);
};

$transformer = new HtmlTransformer();
$validity = new BlockValidityValidator();

$named = $transformer->transform(
    '<main><p>Body</p><a name="comments" id="comments"></a><h2>Leave a Reply.</h2><p><a href="#comments">0 Comments</a></p></main>'
)->toArray();
$namedMarkup = (string) ( $named['serialized_blocks'] ?? '' );
$namedFallbacks = $named['fallbacks'] ?? array();
$assert(array() === $namedFallbacks, '1: empty named fragment target records no fallback', json_encode($namedFallbacks));
$assert(! str_contains($namedMarkup, '<!-- wp:html'), '2: empty named fragment target does not emit core/html', $namedMarkup);
$assert(str_contains($namedMarkup, 'id="comments"'), '3: fragment id survives in saved markup', $namedMarkup);
$assert(str_contains($namedMarkup, '"anchor":"comments"'), '4: fragment id is the block HTML anchor attribute', $namedMarkup);
$assert(
    'pass' === ( $validity->validateBlocks($named['blocks'] ?? array())['status'] ?? '' ),
    '5: named fragment target remains Gutenberg-valid',
    json_encode($validity->validateBlocks($named['blocks'] ?? array()))
);
$assert(str_contains($namedMarkup, 'href="#comments"'), '6: same-page hash link is preserved', $namedMarkup);
$assert(str_contains($namedMarkup, 'Leave a Reply.'), '7: following sibling still converts', $namedMarkup);

$emptyParagraphTarget = $transformer->transform(
    '<main><nav><a href="#services">Services</a></nav><p id="services"></p><section><h2>What we do</h2></section></main>'
)->toArray();
$emptyParagraphMarkup = (string) ($emptyParagraphTarget['serialized_blocks'] ?? '');
$assert(array() === ($emptyParagraphTarget['fallbacks'] ?? array()), '15: referenced empty paragraph target converts without fallback');
$assert(1 === substr_count($emptyParagraphMarkup, 'id="services"') && 1 === substr_count($emptyParagraphMarkup, '"anchor":"services"'), '16: referenced empty paragraph target is projected exactly once to a native block anchor', $emptyParagraphMarkup);
$assert(str_contains($emptyParagraphMarkup, '"url":"#services"') && str_contains($emptyParagraphMarkup, 'What we do'), '17: source fragment link and following native content survive', $emptyParagraphMarkup);
$assert('pass' === ($validity->validateBlocks($emptyParagraphTarget['blocks'] ?? array())['status'] ?? ''), '18: referenced empty paragraph target remains Gutenberg-valid');

$nameOnly = $transformer->transform(
    '<main><a name="section"></a><h2>Section</h2></main>'
)->toArray();
$nameOnlyMarkup = (string) ( $nameOnly['serialized_blocks'] ?? '' );
$assert(array() === ( $nameOnly['fallbacks'] ?? array() ), '8: name-only fragment target records no fallback', json_encode($nameOnly['fallbacks'] ?? array()));
$assert(str_contains($nameOnlyMarkup, 'id="section"'), '9: name without id maps to the same fragment identifier', $nameOnlyMarkup);
$assert(! str_contains($nameOnlyMarkup, '<!-- wp:html'), '10: name-only fragment target does not emit core/html', $nameOnlyMarkup);

$collision = $transformer->transform(
    '<main><div id="comments"><p>Existing</p></div><a name="comments" id="comments"></a></main>'
)->toArray();
$collisionMarkup = (string) ( $collision['serialized_blocks'] ?? '' );
$assert(array() === ( $collision['fallbacks'] ?? array() ), '11: colliding empty named target records no fallback', json_encode($collision['fallbacks'] ?? array()));
$assert(1 === preg_match_all('/id="comments"/', $collisionMarkup), '12: colliding fragment id is not duplicated', $collisionMarkup);
$assert(str_contains($collisionMarkup, 'Existing'), '13: the existing id owner still converts', $collisionMarkup);

$hrefEmpty = $transformer->transform(
    '<main><a href="/x"></a><p>After</p></main>'
)->toArray();
$assert(
    array() === $hrefEmpty['fallbacks'] && str_contains($hrefEmpty['serialized_blocks'], 'href="/x"'),
    '14: an empty destination-bearing anchor remains a native link rather than a fragment target',
    json_encode($hrefEmpty['fallbacks'] ?? array())
);

// An empty inline target at the start of a heading or paragraph gives its id to
// the block, or stays in the text when the block cannot take it.
$held = static fn (string $id): string => '<mark id="' . $id . '" style="position:absolute" role="none">' . "\u{2060}" . '</mark>';
$paragraph = static fn (string $id, string $text): string => '<!-- wp:paragraph {"anchor":"' . $id . '"} --><p id="' . $id . '">' . $text . '</p><!-- /wp:paragraph -->';
$heading = static fn (string $id, string $text): string => '<!-- wp:heading {"anchor":"' . $id . '","level":2} --><h2 id="' . $id . '" class="wp-block-heading">' . $text . '</h2><!-- /wp:heading -->';
$leadingTargets = array(
    'a heading takes the id' => array(
        array( '#What_is_it' ),
        '<h2><span id="What_is_it"></span><b>What is it</b><span class="end"></span></h2>',
        $heading('What_is_it', '<b>What is it</b>'),
    ),
    'a percent-encoded id is unchanged' => array(
        array( '#%D9%85%D8%A7' ),
        '<h2><span id="%D9%85%D8%A7"></span>Two</h2>',
        $heading('%D9%85%D8%A7', 'Two'),
    ),
    'a heading with its own id keeps the target in its text' => array(
        array( '#c' ),
        '<h2 id="own"><span id="c"></span>Has its own id</h2>',
        $heading('own', $held('c') . 'Has its own id'),
    ),
    'a paragraph takes the id' => array(
        array( '#d' ),
        '<p><a id="d"></a>Text</p>',
        $paragraph('d', 'Text'),
    ),
    'a paragraph takes an id nothing links to' => array(
        array(),
        '<p><a id="d"></a>Text</p>',
        $paragraph('d', 'Text'),
    ),
    'a paragraph with its own id keeps a percent-encoded target' => array(
        array( '#%D9%85' ),
        '<p id="own"><a id="%D9%85"></a>Text</p>',
        $paragraph('own', $held('%D9%85') . 'Text'),
    ),
    'a second linked target stays in the text' => array(
        array( '#e', '#f' ),
        '<p><span id="e"></span><a name="f"></a>Text</p>',
        $paragraph('e', $held('f') . 'Text'),
    ),
    'the linked target wins over an unlinked one' => array(
        array( '#f' ),
        '<h2><span id="e"></span><span id="f"></span>Text</h2>',
        $heading('f', 'Text'),
    ),
    'an unlinked target the block cannot take adds nothing' => array(
        array(),
        '<h2 id="own"><span id="c"></span>Text</h2>',
        $heading('own', 'Text'),
    ),
    'a repeated id goes to its first element only' => array(
        array( '#c' ),
        '<h2><span id="c"></span>One</h2><h2><span id="c"></span>Two</h2>',
        $heading('c', 'One') . '<!-- wp:heading {"level":2} --><h2 class="wp-block-heading">Two</h2><!-- /wp:heading -->',
    ),
    'a target a script fills keeps its element' => array(
        array( '#d' ),
        '<p><a id="d"></a>Text</p><script>document.getElementById("d").textContent = "New";</script>',
        '<!-- wp:paragraph --><p><a id="d"></a>Text</p><!-- /wp:paragraph -->',
    ),
    'a painted target keeps its element' => array(
        array( '#d' ),
        '<style>.dot{background:red;padding:4px}</style><p><a class="dot" id="d"></a>Text</p>',
        '<!-- wp:paragraph --><p><a class="dot" id="d"></a>Text</p><!-- /wp:paragraph -->',
    ),
    'an id an author rule names does not move to the block' => array(
        array( '#c' ),
        '<style>#c{color:red}</style><h2><span id="c"></span>Text</h2>',
        '<!-- wp:heading {"level":2} --><h2 class="wp-block-heading">' . $held('c') . 'Text</h2><!-- /wp:heading -->',
    ),
);
foreach ( $leadingTargets as $case => [$hrefs, $source, $expected] ) {
    $links = implode(' ', array_map(static fn (string $href): string => '<a href="' . $href . '">Go</a>', $hrefs));
    $result = $transformer->transform('<main><p>Links ' . $links . '</p>' . $source . '</main>')->toArray();
    $markup = (string) ( $result['serialized_blocks'] ?? '' );
    $assert(str_contains($markup, $expected), $case, $markup);
    foreach ( $hrefs as $href ) {
        $assert(str_contains($markup, 'href="' . $href . '"'), $case . ': the link keeps its href', $markup);
        $assert(1 === substr_count($markup, ' id="' . substr($href, 1) . '"'), $case . ': the linked id is on the page once', $markup);
    }
    $assert('pass' === ( $validity->validateBlocks($result['blocks'] ?? array())['status'] ?? '' ), $case . ': blocks stay Gutenberg-valid', $markup);
}

if ( $failures > 0 ) {
    fwrite(STDERR, PHP_EOL . "empty named fragment target tests: {$passes} passed, {$failures} FAILED" . PHP_EOL);
    exit(1);
}
fwrite(STDOUT, "empty named fragment target tests: {$passes} passed" . PHP_EOL);
