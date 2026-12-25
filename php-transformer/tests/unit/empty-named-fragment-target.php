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

// An empty inline that only names a link target inside a text block: the
// block takes the first one as its anchor, any other stays in the content.
$toc = '<ul><li><a href="#What_is_it">What is it</a></li><li><a href="#%D9%85%D8%A7">b</a></li><li><a href="#c">c</a></li></ul>';
$inlineTargets = array(
    'a heading takes the id of the empty span at its start' => array(
        $toc . '<h2><span class="toc" id="What_is_it"></span><b>What is it</b><span class="end"></span></h2>',
        array( 'href="#What_is_it"', '"anchor":"What_is_it"', '<h2 id="What_is_it" class="wp-block-heading"><b>What is it</b></h2>' ),
    ),
    'a percent-encoded id is unchanged in the link and the anchor' => array(
        $toc . '<h2><span id="%D9%85%D8%A7"></span><span style="color:#930">Two</span></h2>',
        array( 'href="#%D9%85%D8%A7"', '"anchor":"%D9%85%D8%A7"', '<h2 id="%D9%85%D8%A7" class="wp-block-heading has-text-color" style="color:#930">Two</h2>' ),
    ),
    'a heading with its own id keeps the inner target in its content' => array(
        $toc . '<h2 id="own"><span id="c"></span>Has its own id</h2>',
        array( '"anchor":"own"', '<h2 id="own" class="wp-block-heading"><span id="c"></span>Has its own id</h2>' ),
    ),
    'two targets in one heading both survive' => array(
        '<style>*{box-sizing:border-box}</style><h2><span id="one"></span><span id="%D8%A8"></span>Title</h2>',
        array( '<h2 id="one" class="wp-block-heading"><span id="%D8%A8"></span>Title</h2>' ),
    ),
    'a target inside the first format of a heading is at its start' => array(
        '<h2><b><i id="deep"></i>Title</b></h2>',
        array( '<h2 id="deep" class="wp-block-heading"><b>Title</b></h2>' ),
    ),
    'a target after the text stays where it is' => array(
        '<h2>Title<span id="after"></span></h2>',
        array( '<h2 class="wp-block-heading">Title<span id="after"></span></h2>' ),
    ),
    'a paragraph takes the id of an empty anchor' => array(
        '<p><a id="d"></a>Text</p>',
        array( '"anchor":"d"', '<p id="d">Text</p>' ),
    ),
    'a paragraph holding only a target keeps it' => array(
        '<p><a href="#only">Go</a></p><p><a name="only"></a></p>',
        array( '<p id="only" class="blocks-engine-empty-source-paragraph"></p>' ),
    ),
    'an empty heading holding a linked target keeps it' => array(
        '<p><a href="#only">Go</a></p><h2><span id="only"></span></h2>',
        array( '<h2 id="only" class="wp-block-heading blocks-engine-empty-source-paragraph"></h2>' ),
    ),
    'a list item takes a linked target' => array(
        '<p><a href="#item">Go</a></p><ul><li><span id="item"></span>Item</li></ul>',
        array( '<li id="item">Item</li>' ),
    ),
    'an empty span without an id adds nothing' => array(
        '<h2><span></span>Title<span class="end"></span></h2>',
        array( '<!-- wp:heading {"level":2} --><h2 class="wp-block-heading">Title</h2>' ),
    ),
    'a repeated heading does not repeat the id' => array(
        '<h2><span id="same"></span>Title</h2><h2><span id="same"></span>Title</h2>',
        array( '<h2 id="same" class="wp-block-heading">Title</h2>', '<h2 class="wp-block-heading">Title</h2>' ),
    ),
    'a repeated paragraph does not repeat the name' => array(
        '<p><a name="same"></a>Text</p><p><a name="same"></a>Text</p>',
        array( '<p id="same">Text</p>', '<p>Text</p>' ),
    ),
    'a target an author rule selects by id does not style the block' => array(
        '<style>#hook{color:#00f}</style><h2><span id="hook"></span>Title</h2>',
        array( '<h2 class="wp-block-heading"><span id="hook"></span>Title</h2>' ),
    ),
);
foreach ( $inlineTargets as $case => list($html, $expected) ) {
    $result = $transformer->transform('<main>' . $html . '</main>')->toArray();
    $markup = (string) ( $result['serialized_blocks'] ?? '' );
    foreach ( $expected as $fragment ) {
        $assert(str_contains($markup, $fragment), $case, $markup);
    }
    preg_match_all('/\sid="([^"]*)"/', $markup, $ids);
    $assert($ids[1] === array_unique($ids[1]), $case . ': ids are unique', $markup);
    $assert(array() === ( $result['fallbacks'] ?? array() ), $case . ': no fallback', json_encode($result['fallbacks'] ?? array()));
    $validation = $validity->validateBlocks($result['blocks'] ?? array());
    $assert('pass' === ( $validation['status'] ?? '' ), $case . ': valid blocks', json_encode($validation));
}

if ( $failures > 0 ) {
    fwrite(STDERR, PHP_EOL . "empty named fragment target tests: {$passes} passed, {$failures} FAILED" . PHP_EOL);
    exit(1);
}
fwrite(STDOUT, "empty named fragment target tests: {$passes} passed" . PHP_EOL);
