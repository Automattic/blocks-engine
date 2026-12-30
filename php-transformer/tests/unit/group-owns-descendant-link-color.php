<?php
declare(strict_types=1);

/**
 * An article container whose links are coloured by a descendant rule
 * (`.article-body a{color:var(--wine)}`) imports with that colour on the
 * core/group's link colour control (`style.elements.link.color.text`), the
 * control an editor uses to recolour the links. The links still render the
 * source colour, and once an editor changes the group's link colour, the
 * links follow it: the author rule yields its colour to the block control.
 *
 * The rendered colour is checked with a small cascade over the compiled
 * stylesheets plus the rule core's elements support prints for the group
 * (`.wp-elements-* a:where(:not(.wp-element-button))`), placed before the
 * theme's stylesheets, the order least favourable to the block control.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$css = ':root{--ink:#192b2b;--wine:#772f3b;--serif:Georgia,serif}'
    . 'body{color:var(--ink);font-family:Arial,sans-serif}a{color:inherit}a:hover{color:var(--wine)}'
    . '.article-wrap{max-width:850px;margin:0 auto;padding:44px 5vw}'
    . '.article-body{font:20px/1.85 var(--serif);padding-top:28px}.article-body p{margin:0 0 1.3em}'
    . '.article-body a{color:var(--wine)}'
    . '.breadcrumb{font-size:13px}'
    . '@media print{a{color:black}}';
$html = '<!doctype html><html><head><style>' . $css . '</style></head><body><main class="article-wrap">'
    . '<nav class="breadcrumb"><a href="/">Home</a> / Posts</nav><h1>Post title</h1>'
    . '<article class="article-body"><p>First paragraph with <a href="https://example.com/a">a source link</a> inside.</p>'
    . '<p>Second paragraph with <a href="https://example.com/b">another link</a>.</p></article></main></body></html>';

$result = (new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray();
$blocks = (string) ($result['serialized_blocks'] ?? '');

$stylesheets = array();
foreach ( ($result['assets'] ?? array()) as $asset ) {
    if ( str_ends_with((string) ($asset['path'] ?? ''), '.css') ) {
        $stylesheets[] = (string) ($asset['content'] ?? '');
    }
}

$failures = array();

if ( ! preg_match('/<!--\s*wp:group\s+(\{(?:(?!-->).)*"className":"article-body"(?:(?!-->).)*\})\s*-->/s', $blocks, $groupMatch) ) {
    throw new RuntimeException('The article body imports as core/group: ' . $blocks);
}
$group = (array) json_decode($groupMatch[1], true);

// 1. The group carries its links' colour on its link colour control.
$owned = (string) ($group['style']['elements']['link']['color']['text'] ?? '');
if ( preg_match('/^var:preset\|color\|([a-z0-9-]+)$/', $owned, $preset) ) {
    $owned = 'var(--wp--preset--color--' . $preset[1] . ')';
}
if ( '' === $owned ) {
    $failures[] = 'core/group carries the article links\' colour as style.elements.link.color.text: ' . $groupMatch[1];
}
// Core's save() marks a block with a link colour; without it the block is invalid.
if ( ! preg_match('/<article class="[^"]*\bhas-link-color\b[^"]*\barticle-body\b|<article class="[^"]*\barticle-body\b[^"]*\bhas-link-color\b/', $blocks) ) {
    $failures[] = 'the saved group markup carries has-link-color';
}
// The breadcrumb's link is not the article's; its group owns no link colour.
if ( preg_match('/<!--\s*wp:group\s+(\{(?:(?!-->).)*"className":"breadcrumb(?:(?!-->).)*\})\s*-->/s', $blocks, $crumb)
    && isset(json_decode($crumb[1], true)['style']['elements']['link']) ) {
    $failures[] = 'a container whose links are not coloured by a rule through it owns no link colour: ' . $crumb[1];
}

/** @return array<string, string> custom properties declared on :root */
$rootProperties = static function (string $css): array {
    preg_match_all('/:root\{([^}]*)\}/', $css, $roots);
    $properties = array();
    foreach ( $roots[1] as $body ) {
        preg_match_all('/(--[A-Za-z0-9_-]+)\s*:\s*([^;]+)/', $body, $pairs, PREG_SET_ORDER);
        foreach ( $pairs as $pair ) {
            $properties[ $pair[1] ] = trim($pair[2]);
        }
    }

    return $properties;
};

/** Top-level `selector{declarations}` rules; at-rule blocks are skipped. */
$topLevelRules = static function (string $stylesheet): array {
    $rules = array();
    $depth = 0;
    $start = 0;
    $skip = false;
    $prelude = '';
    $bodyStart = 0;
    for ( $i = 0, $length = strlen($stylesheet); $i < $length; ++$i ) {
        if ( '{' === $stylesheet[ $i ] ) {
            if ( 0 === $depth ) {
                $prelude = trim(substr($stylesheet, $start, $i - $start));
                $skip = str_starts_with($prelude, '@');
                $bodyStart = $i + 1;
            }
            ++$depth;
        } elseif ( '}' === $stylesheet[ $i ] ) {
            --$depth;
            if ( 0 === $depth ) {
                if ( ! $skip ) {
                    $rules[] = array( $prelude, substr($stylesheet, $bodyStart, $i - $bodyStart) );
                }
                $start = $i + 1;
            }
        }
    }

    return $rules;
};

/**
 * The resting colour each rendered article link resolves to when the group's
 * link colour is `$groupLinkColor`.
 *
 * @return list<string>
 */
$renderedLinkColors = static function (string $groupLinkColor) use ($blocks, $stylesheets, $rootProperties, $topLevelRules): array {
    $stylesheet = ('' === $groupLinkColor ? '' : '.wp-elements-probe a:where(:not(.wp-element-button)){color:' . $groupLinkColor . '}')
        . implode('', $stylesheets);
    $properties = $rootProperties($stylesheet);
    $resolve = static function (string $value) use (&$resolve, $properties): string {
        $value = trim($value);
        if ( preg_match('/^var\(\s*(--[A-Za-z0-9_-]+)\s*(?:,\s*(.+))?\)$/s', $value, $var) ) {
            return isset($properties[ $var[1] ]) ? $resolve($properties[ $var[1] ]) : $resolve((string) ($var[2] ?? ''));
        }

        return strtolower($value);
    };
    $rules = $topLevelRules($stylesheet);

    $markup = (string) preg_replace('/<!--.*?-->/s', '', $blocks);
    $markup = (string) preg_replace('/(<article class=")/', '$1wp-elements-probe ', $markup, 1);
    $document = new DOMDocument();
    $document->loadHTML('<html><body>' . $markup . '</body></html>', LIBXML_NOERROR);
    $article = $document->getElementsByTagName('article')->item(0);
    if ( ! $article instanceof DOMElement ) {
        throw new RuntimeException('The article group renders: ' . $markup);
    }

    $colors = array();
    foreach ( $article->getElementsByTagName('a') as $anchor ) {
        $chain = array();
        for ( $node = $anchor; $node instanceof DOMElement; $node = $node->parentNode ) {
            array_unshift($chain, $node);
        }
        $color = '';
        foreach ( $chain as $element ) {
            $winner = null;
            foreach ( $rules as $order => [ $selectorList, $body ] ) {
                if ( ! preg_match_all('/(?:^|;)\s*color\s*:\s*([^;]+)/', $body, $declarations) ) {
                    continue;
                }
                $value = trim((string) end($declarations[1]));
                $important = (bool) preg_match('/!\s*important$/i', $value);
                $value = trim((string) preg_replace('/!\s*important$/i', '', $value));
                foreach ( explode(',', $selectorList) as $selector ) {
                    $selector = trim($selector);
                    if ( '' === $selector || preg_match('/:(?:hover|focus|active|visited)|::/', $selector) ) {
                        continue;
                    }
                    $parsed = CssSelectorMatcher::parse($selector);
                    if ( ! CssSelectorMatcher::matches($element, $parsed)['matches'] ) {
                        continue;
                    }
                    $rank = array_merge(array( $important ? 1 : 0 ), CssSelectorMatcher::specificityCounts($parsed), array( $order ));
                    if ( null === $winner || $rank > $winner[0] ) {
                        $winner = array( $rank, $value );
                    }
                }
            }
            if ( preg_match('/(?:^|;)\s*color\s*:\s*([^;]+)/', $element->getAttribute('style'), $inline) && (null === $winner || 0 === $winner[0][0]) ) {
                $winner = array( array( 0 ), trim($inline[1]) );
            }
            if ( null !== $winner && ! in_array(strtolower($winner[1]), array( 'inherit', 'unset' ), true) ) {
                $color = $resolve($winner[1]);
            }
        }
        $colors[] = $color;
    }

    return $colors;
};

// 2. The links render the source colour.
foreach ( $renderedLinkColors($owned) as $index => $color ) {
    if ( '#772f3b' !== $color ) {
        $failures[] = 'article link ' . $index . ' rests at the source colour #772f3b, got ' . $color;
    }
}
// 3. An editor's group link colour reaches the links.
foreach ( $renderedLinkColors('#ff0000') as $index => $color ) {
    if ( '#ff0000' !== $color ) {
        $failures[] = 'article link ' . $index . ' follows the group link colour #ff0000, got ' . $color;
    }
}

// A capture can flatten `.link-region a` into an engine-class selector.
// Recover the original scope for the resting color, not the hover color or unrelated typography.
$capturedCss = '.link-region{padding:1em;font-family:Georgia,serif}'
    . '.link-region a{color:#684693b3;text-decoration:none}.link-region a:hover{color:#382348}';
$captured = '<!doctype html><html><head><style data-blocks-engine-node-id="n1">' . $capturedCss . '</style></head>'
    . '<body><footer class="link-region" data-blocks-engine-node-id="n2">'
    . '<p><a href="/one" data-blocks-engine-node-id="n3">One</a></p>'
    . '<p><a href="/two" data-blocks-engine-node-id="n4">Two</a></p></footer></body></html>';
$nodes = array();
foreach ( array( 'n1', 'n2', 'n3', 'n4' ) as $id ) {
    $nodes[ $id ] = array(
        'children' => array(),
        'viewports' => array( 'desktop' => array( 'border_box' => array( 'x' => 0, 'y' => 0, 'width' => 10, 'height' => 10 ), 'used_styles' => array() ) ),
    );
}
$rules = array();
$matches = array();
foreach ( array( '.link-region', '.link-region a', '.link-region a:hover' ) as $index => $selector ) {
    $arm = array( 'text' => $selector );
    if ( 2 === $index ) {
        $arm += array( 'matched_as' => '.link-region a', 'state' => array( 'hover' ) );
    }
    $rules[] = array( 'sheet' => 0, 'path' => array( $index ), 'selector' => $selector, 'selectors' => array( $arm ) );
    $matches[] = array( 0 === $index ? array( 'n2' ) : array( 'n3', 'n4' ) );
}
$tree = array(
    'schema' => BoxTree::SCHEMA,
    'source_path' => 'index.html',
    'viewports' => array( 'desktop' => array( 'width' => 1440, 'height' => 900 ) ),
    'nodes' => $nodes,
    'rule_matches' => array(
        'schema' => BoxTree::RULE_MATCHES_SCHEMA,
        'sheets' => array( array( 'owner' => 'n1', 'inline' => 0 ) ),
        'rules' => $rules,
        'viewports' => array( 'desktop' => $matches ),
    ),
);
$compiled = ( new HtmlTransformer() )->transform($captured, array( 'box_tree' => $tree ))->toArray();
$compiledCss = implode('', array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $compiled['assets'] ?? array()));
if ( ! preg_match('/<!--\s*wp:group\s+(\{(?:(?!-->).)*"className":"link-region(?:(?!-->).)*\})\s*-->/s', (string) $compiled['serialized_blocks'], $footer) ) {
    throw new RuntimeException('Captured footer did not import as a group');
}
$footerAttrs = (array) json_decode($footer[1], true);
if ( '#684693b3' !== ($footerAttrs['style']['elements']['link']['color']['text'] ?? null)
    || ! preg_match('/<footer class="[^"]*\bhas-link-color\b/', (string) $compiled['serialized_blocks'])
    || str_contains($compiledCss, 'color:#684693b3')
    || ! preg_match('/\.be-m-[^{}]*\{text-decoration:none\}/', $compiledCss)
    || ! preg_match('/\.be-m-[^{}]*:hover\{color:#382348\}/', $compiledCss) ) {
    $failures[] = 'only the compiled resting link color yields to the footer control';
}
if ( ! str_contains($compiledCss, 'font-family:Georgia,serif') ) {
    $failures[] = 'link ownership keeps the footer font rule in author CSS';
}

// Core has a menu's links inherit their item's colour over the group's link
// control: the rule through the group keeps painting them, and the control
// stands for the group's plain links alone.
foreach ( array( '' => false, '<p>Call <a href="/call">us</a></p>' => true ) as $plain => $owns ) {
    $menu = ( new HtmlTransformer() )->transform('<!doctype html><html><head><style>footer{background:#222}footer a{color:#eee}</style></head><body><main><h1>Home</h1></main>'
        . '<footer><nav><ul><li><a href="/">Home</a></li><li><a href="/about">About</a></li></ul></nav>' . $plain . '</footer></body></html>', array())->toArray();
    if ( ! preg_match('/wp-block-navigation-item__content[^{}]*\{[^{}]*color:#eee/', implode("\n", array_column($menu['assets'], 'content'))) ) {
        $failures[] = 'the footer rule still paints the menu links';
    }
    if ( $owns !== str_contains((string) $menu['serialized_blocks'], '"elements":{"link":{"color":{"text":"#eee"}}}') ) {
        $failures[] = 'the footer link control stands for its plain links alone';
    }
}

if ( array() !== $failures ) {
    fwrite(STDERR, "FAIL group-owns-descendant-link-color\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}

echo "PASS group-owns-descendant-link-color\n";
