<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// `.card img` matches two linked images. The more specific rule on one of them
// keeps its declarations on that image's own leaf; the plain image must still
// be reached by the shared rule.
$source = '<style>.card{height:118px;padding:0 18px;display:flex;align-items:center;justify-content:center}'
    . '.card img{width:auto!important;height:auto!important;max-width:94%!important;max-height:84px!important;object-fit:contain}'
    . '.card img.boost{transform:scale(1.2)}</style>'
    . '<main><h1>Partners</h1>'
    . '<div><a href="/a"><div class="card"><img class="boost" src="/boosted.png" alt="Boosted"></div></a></div>'
    . '<div><a href="/b"><div class="card"><img src="/plain.png" alt="Plain"></div></a></div></main>';
$result = (new HtmlTransformer())->transform($source, array())->toArray();
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));

$document = new DOMDocument();
@$document->loadHTML($result['serialized_blocks']);
$xpath = new DOMXPath($document);
$matcher = new CssSelectorMatcher();
preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);

foreach ( array( 'Boosted', 'Plain' ) as $alt ) {
    $image = $xpath->query('//figure[contains(@class,"wp-block-image")]//img[@alt="' . $alt . '"]')->item(0);
    if ( ! $image instanceof DOMElement ) {
        throw new RuntimeException($alt . ': expected a core/image leaf.');
    }
    $reached = false;
    foreach ( $rules as $rule ) {
        if ( ! str_contains($rule[2], 'object-fit:contain') || ! str_contains($rule[2], 'max-height:84px') ) {
            continue;
        }
        foreach ( CssStylesheetTransformer::splitSelectorList(trim($rule[1])) ?? array() as $selector ) {
            $reached = $reached || $matcher->matches($image, $matcher->parse($selector))['matches'];
        }
    }
    if ( ! $reached ) {
        throw new RuntimeException($alt . ': the shared `.card img` rule no longer reaches this image.');
    }
}

echo "Image leaf arm keeps the authored rule for sibling images passed\n";
