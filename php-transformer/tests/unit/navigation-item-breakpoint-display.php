<?php
declare(strict_types=1);

/**
 * A breakpoint rule that hides one direct navigation link hides its rendered
 * navigation item (#5255).
 *
 * In the source the link is the `<nav>` flex item. core/navigation renders it
 * inside `li.wp-block-navigation-item`, the flex item in WordPress, and Core's
 * `.wp-block-navigation .wp-block-navigation-item{display:flex}` and
 * `.wp-block-navigation .wp-block-navigation-item__content{display:block}`
 * (0,2,0) outranked the projected anchor rule (0,1,1): the link stayed
 * visible, and hiding only the anchor would still leave an empty item taking
 * the row gap. The rule's box generation has to land on the item, above
 * Core's item defaults, under the same breakpoint.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\RuleMatchSelectorCompilation;

$failures = 0;
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if ( ! $condition ) {
        ++$failures;
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
    }
};

// The reduced page from the issue.
$result = ( new HtmlTransformer() )->transform(
    '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Nav hide item</title><style>'
    . 'header{display:flex;justify-content:space-between;align-items:center;padding:20px}'
    . 'nav{display:flex;gap:13px}'
    . '@media(max-width:600px){nav a:nth-child(2){display:none}}'
    . '</style></head><body><header><a href="#">Brand</a><nav><a href="#one">One</a><a href="#two">Two</a><a href="#three">Three</a></nav></header><main><p>Body</p></main></body></html>'
)->toArray();
$markup = (string) ($result['serialized_blocks'] ?? '');
preg_match('/<!-- wp:navigation \{.*?(blocks-engine-source-nav-[A-Za-z0-9-]+)/', $markup, $marker);
$assert(isset($marker[1]) && 3 === substr_count($markup, '<!-- wp:navigation-link '), 'the menu becomes a core/navigation with one navigation-link per source link');

$css = '';
foreach ( $result['assets'] ?? array() as $asset ) {
    if ( 'css' === ($asset['kind'] ?? '') && ! str_contains((string) ($asset['path'] ?? ''), 'engine-support') ) {
        $css .= (string) ($asset['content'] ?? '');
    }
}

// Core's rendering of the menu.
$document = new DOMDocument();
libxml_use_internal_errors(true);
$document->loadHTML(
    '<!DOCTYPE html><html><body><header class="wp-block-group">'
    . '<nav class="wp-block-navigation ' . ($marker[1] ?? '') . ' is-layout-flex"><ul class="wp-block-navigation__container">'
    . '<li class="wp-block-navigation-item wp-block-navigation-link"><a class="wp-block-navigation-item__content" href="#one"><span class="wp-block-navigation-item__label">One</span></a></li>'
    . '<li class="wp-block-navigation-item wp-block-navigation-link"><a class="wp-block-navigation-item__content" href="#two"><span class="wp-block-navigation-item__label">Two</span></a></li>'
    . '<li class="wp-block-navigation-item wp-block-navigation-link"><a class="wp-block-navigation-item__content" href="#three"><span class="wp-block-navigation-item__label">Three</span></a></li>'
    . '</ul></nav></header></body></html>'
);
libxml_clear_errors();
libxml_use_internal_errors(false);

$core = CssSelectorMatcher::specificity(CssSelectorMatcher::parse('.wp-block-navigation .wp-block-navigation-item'));
$hidden = array();
( new CssStylesheetTransformer() )->visitStyleRules($css, static function (string $prelude, string $body, array $conditions) use ($document, $core, &$hidden): void {
    if ( ! str_contains($body, 'display:none') || array( '@media(max-width:600px)' ) !== array_map(static fn ($condition): string => str_replace(' ', '', (string) $condition), $conditions) ) {
        return;
    }
    foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
        $parsed = CssSelectorMatcher::parse(trim($selector));
        if ( ! $parsed['supported'] || CssSelectorMatcher::specificity($parsed) <= $core ) {
            continue;
        }
        foreach ( $document->getElementsByTagName('li') as $item ) {
            $match = CssSelectorMatcher::matches($item, $parsed, true);
            if ( $match['supported'] && $match['matches'] ) {
                $hidden[] = trim($item->textContent);
            }
        }
    }
});
$assert(array( 'Two' ) === array_values(array_unique($hidden)), 'at the breakpoint only the second rendered item is hidden, above Core\'s item display: ' . json_encode($hidden));

// A class hides the link: the class stands on the rendered item, where Core's
// item display outranks it. An item the source has of its own stays.
$itemRules = static function (string $css, string $menu): string {
    $result = ( new HtmlTransformer() )->transform('<style>nav,nav ul{display:flex;gap:32px}' . $css . '</style><header><nav>' . $menu . '</nav></header><main><p>Body</p></main>')->toArray();
    preg_match_all('/(@media[^{]*\{)?\.wp-block-navigation-item(?::not\([^)]*\))+\.third(\{display:[a-z]+\})/', implode("\n", array_column($result['assets'] ?? array(), 'content')), $found, PREG_SET_ORDER);
    return implode(' ', array_map(static fn (array $rule): string => $rule[1] . $rule[2], $found));
};
$links = '<a href="#one">One</a><a href="#two">Two</a><a class="third" href="#three">Three</a>';
$assert('{display:none}' === $itemRules('@media(max-width:600px){.third{display:none}}', $links), 'a link its class hides on phones takes its item with it');
$assert('{display:none} {display:flex}' === $itemRules('.third{display:none}@media(max-width:600px){.third{display:block}}', $links), 'the item of a phone-only link leaves no gap on a desktop, and comes back on phones');
$assert('' === $itemRules('.third{display:none}', '<ul><li><a href="#one">One</a></li><li><a href="#two">Two</a></li><li><a class="third" href="#three">Three</a></li></ul>'), 'an item the source has of its own stays');

require dirname(__DIR__) . '/contract/box-tree-evidence-fixture.php';
$fixture = require dirname(__DIR__) . '/fixtures/navigation-capture-breakpoint.php';
$direct = '<a data-node="a" href="#one">One</a><a data-node="b" href="#two">Two</a><a data-node="c" href="#three">Three</a>';
$list = '<ul data-node="l" class="entries"><li data-node="i"><a href="#one">One</a></li><li><a href="#two">Two</a></li><li><a href="#three">Three</a></li></ul>';
$media = '@media (max-width:600px)';
$cases = array(
    'always available' => array('<header><nav data-node="n">' . $direct . '</nav></header>', 'nav{display:flex;align-items:flex-end;gap:21px}' . $media . '{nav > a:nth-child(2){display:none}}', array(
        array('nav', array(0), array(), array('n')), array('nav > a:nth-child(2)', array(1, 0), array($media), array('b')),
    ), 'never', '.wp-block-navigation-item'),
    'native opener' => array('<header><button type="button" class="switch" aria-label="Menu" aria-controls="panel" aria-expanded="false">☰</button><nav data-node="n" id="panel">' . $list . '</nav></header>', '.switch{display:none}.entries{display:flex}' . $media . '{.switch{display:block}#panel{display:none}#panel.open{display:block}.entries > li:first-child{display:none}}', array(
        array('#panel', array(2, 1), array($media), array('n')), array('.entries > li:first-child', array(2, 3), array($media), array('i')),
    ), 'mobile', '.wp-block-navigation-item'),
    'links elsewhere' => array('<header><nav data-node="n">' . $list . '</nav></header><footer><nav class="alternate">' . str_replace(array('data-node="a"', 'data-node="b"', 'data-node="c"'), array('data-node="fa"', 'data-node="fb"', 'data-node="fc"'), $direct) . '</nav></footer>', '.entries{display:flex}.alternate{display:none}' . $media . '{nav > .entries{display:none}footer .alternate{display:flex}}', array(
        array('nav > .entries', array(2, 0), array($media), array('l')),
    ), 'never', 'blocks-engine-navigation-list-box-'),
);
$browser = array();
foreach ($cases as $name => [$menu, $sheet, $matches, $overlay, $target]) {
    foreach (array(false, true) as $captured) {
        $artifact = $fixture($menu, $sheet, $matches, $captured);
        if ($captured) {
            $source = $artifact['files']['index.html'];
            $tree = json_decode($artifact['files']['box-tree/index.json'], true, 512, JSON_THROW_ON_ERROR);
            [$projected] = RuleMatchSelectorCompilation::apply($source, array('box_tree' => $tree));
            $assert($source === $projected, $name . ': box rules keep their authored selectors before navigation lowering');
        }
        $compiled = (new ArtifactCompiler())->compile($artifact)->toArray();
        $markup = $compiled['serialized_blocks'] ?? '';
        $styles = implode("\n", array_column($compiled['assets'] ?? array(), 'content'));
        $label = $name . ($captured ? ' (capture)' : ' (files)');
        $assert(str_contains($markup, '"overlayMenu":"' . $overlay . '"'), $label . ': navigation mode');
        $rule = false;
        (new CssStylesheetTransformer())->visitStyleRules($styles, static function (string $selector, string $body, array $conditions) use ($media, $target, &$rule): void {
            if (in_array(str_replace(' ', '', $media), array_map(static fn(string $condition): string => str_replace(' ', '', $condition), $conditions), true)
                && str_contains($selector, $target) && str_contains($body, 'display:none')) $rule = true;
        });
        $assert($rule, $label . ': breakpoint reaches ' . $target);
        if ('always available' === $name) $browser[] = array('css' => $styles, 'markup' => $markup, 'source' => $artifact['files']['index.html']);
    }
}
if ( in_array('--json', $argv ?? array(), true) ) {
    // Also return the failing render so the browser can report its geometry.
    echo json_encode($browser, JSON_THROW_ON_ERROR);
} elseif ( $failures > 0 ) {
    exit(1);
} else {
    echo 'navigation-item-breakpoint-display: passed' . PHP_EOL;
}
