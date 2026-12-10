<?php
declare(strict_types=1);

/**
 * An article container whose text font comes from its own component rule
 * (`.article-body{font:20px/1.85 var(--serif)}`) imports with that font on
 * the core/group's typography attributes, the controls an editor uses to
 * restyle the article. A property with a viewport, print or interaction-state
 * variant (the mobile font size, the print line height, a hover font) stays
 * with the stylesheet only. The rules keep their font for parts detached from
 * the container. The paragraphs still render the source font, and once an
 * editor changes the group's font, they follow it.
 *
 * The rendered font is checked with a small cascade over the compiled
 * stylesheets plus the group's saved inline style.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssFontShorthand;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;

$css = ':root{--ink:#192b2b;--serif:Georgia,serif}'
    . 'body{color:var(--ink);font-family:Arial,sans-serif;font-size:17px;line-height:1.65}'
    . '.article-wrap{max-width:850px;margin:0 auto;padding:44px 5vw}'
    . '.article-body{font:20px/1.85 var(--serif);padding-top:28px}.article-body p{margin:0 0 1.3em}'
    . '.breadcrumb{font-size:13px}.note{font:15px/1.5 var(--serif);margin-top:2em}'
    . '.callout{font-family:var(--serif);padding:1em}.callout:hover{font-family:monospace}'
    . '@media(max-width:760px){.article-body{font-size:19px}}@media print{.article-body{line-height:1.5}}';
$html = '<!doctype html><html><head><style>' . $css . '</style></head><body><main class="article-wrap">'
    . '<nav class="breadcrumb"><a href="/">Home</a> / Posts</nav><h1>Post title</h1>'
    . '<article class="article-body"><p>First paragraph with <a href="https://example.com/a">a source link</a> inside.</p>'
    . '<p>Second paragraph.</p></article><aside class="note"><p>A note.</p><p>Another note.</p></aside><div class="callout"><p>A callout.</p><p>More.</p></div></main></body></html>';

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
$typography = (array) ($group['style']['typography'] ?? array());

// 1. The group carries its own rule's invariant font family.
if ( 'var(--serif)' !== ($typography['fontFamily'] ?? null) ) {
    $failures[] = 'core/group carries the article font as style.typography.fontFamily var(--serif): ' . $groupMatch[1];
}
// The size changes at a breakpoint and the line height in print; a block value would freeze them.
if ( isset($typography['fontSize']) || isset($typography['lineHeight']) ) {
    $failures[] = 'a font size or line height with a viewport or print variant stays in the stylesheet: ' . $groupMatch[1];
}
// A rule with no variant hands the group its whole font.
if ( ! preg_match('/<!--\s*wp:group\s+(\{(?:(?!-->).)*"className":"note"(?:(?!-->).)*\})\s*-->/s', $blocks, $noteMatch) ) {
    throw new RuntimeException('The note imports as core/group: ' . $blocks);
}
$noteTypography = (array) (json_decode($noteMatch[1], true)['style']['typography'] ?? array());
if ( array( 'fontFamily' => 'var(--serif)', 'fontSize' => '15px', 'lineHeight' => '1.5' ) != $noteTypography ) {
    $failures[] = 'core/group carries the note\'s whole font as typography attributes: ' . $noteMatch[1];
}
// A hover font would lose to a block value, so the callout keeps its rule.
if ( preg_match('/<!--\s*wp:group\s+(\{(?:(?!-->).)*"className":"callout(?:(?!-->).)*\})\s*-->/s', $blocks, $callout)
    && isset(json_decode($callout[1], true)['style']['typography']['fontFamily']) ) {
    $failures[] = 'a container whose font changes on hover owns none: ' . $callout[1];
}
// The breadcrumb's own rule sets only a size, and nothing else claims a font.
if ( preg_match('/<!--\s*wp:group\s+(\{(?:(?!-->).)*"className":"breadcrumb(?:(?!-->).)*\})\s*-->/s', $blocks, $crumb)
    && isset(json_decode($crumb[1], true)['style']['typography']['fontFamily']) ) {
    $failures[] = 'a container whose own rule sets no font family owns none: ' . $crumb[1];
}

/** Top-level `selector{declarations}` rules, and those of screen media blocks when `$width` falls inside them. */
$rulesAt = static function (string $stylesheet, int $width): array {
    $rules = array();
    $depth = 0;
    $start = 0;
    $media = null;
    for ( $i = 0, $length = strlen($stylesheet); $i < $length; ++$i ) {
        if ( '{' === $stylesheet[ $i ] ) {
            $prelude = trim(substr($stylesheet, $start, $i - $start));
            if ( 0 === $depth && str_starts_with($prelude, '@') ) {
                $media = preg_match('/^@media\s*\(max-width:\s*(\d+)px\)$/', $prelude, $max) && $width <= (int) $max[1];
            } elseif ( (0 === $depth || (1 === $depth && true === $media)) ) {
                $end = strpos($stylesheet, '}', $i);
                $rules[] = array( $prelude, substr($stylesheet, $i + 1, (int) $end - $i - 1) );
                $start = (int) $end + 1;
                $i = (int) $end;
                continue;
            }
            ++$depth;
            $start = $i + 1;
        } elseif ( '}' === $stylesheet[ $i ] ) {
            --$depth;
            $start = $i + 1;
            if ( 0 === $depth ) {
                $media = null;
            }
        }
    }

    return $rules;
};

/** One element's declared value for a font longhand, `font` shorthands expanded. */
$declared = static function (string $body, string $property): ?string {
    $value = null;
    foreach ( CssRuleAnalyzer::declarationList($body) as $declaration ) {
        if ( $property === $declaration['name'] ) {
            $value = $declaration['value'];
        } elseif ( 'font' === $declaration['name'] ) {
            $value = CssFontShorthand::expand($declaration['value'], true)[ $property ] ?? $value;
        }
    }

    return $value;
};

/**
 * Each paragraph's computed `$property` in the `$container` group at `$width` when the
 * group's saved inline style is `$groupStyle`.
 *
 * @return list<string>
 */
$rendered = static function (string $container, string $property, int $width, ?string $groupStyle = null) use ($blocks, $stylesheets, $rulesAt, $declared): array {
    $stylesheet = implode('', $stylesheets);
    preg_match_all('/(--[A-Za-z0-9_-]+)\s*:\s*([^;}]+)/', $stylesheet, $pairs, PREG_SET_ORDER);
    $properties = array();
    foreach ( $pairs as $pair ) {
        $properties[ $pair[1] ] ??= trim($pair[2]);
    }
    $resolve = static fn (string $value): string => strtolower((string) preg_replace_callback('/var\(\s*(--[A-Za-z0-9_-]+)\s*\)/', static fn (array $var): string => $properties[ $var[1] ] ?? $var[0], trim($value)));
    $rules = $rulesAt($stylesheet, $width);

    $markup = (string) preg_replace('/<!--.*?-->/s', '', $blocks);
    $document = new DOMDocument();
    $document->loadHTML('<html><body>' . $markup . '</body></html>', LIBXML_NOERROR);
    $group = $document->getElementsByTagName($container)->item(0);
    if ( ! $group instanceof DOMElement ) {
        throw new RuntimeException("The {$container} group renders: " . $markup);
    }
    if ( null !== $groupStyle ) {
        $group->setAttribute('style', $groupStyle);
    }

    $values = array();
    foreach ( $group->getElementsByTagName('p') as $paragraph ) {
        $chain = array();
        for ( $node = $paragraph; $node instanceof DOMElement; $node = $node->parentNode ) {
            array_unshift($chain, $node);
        }
        $value = '';
        foreach ( $chain as $element ) {
            $winner = null;
            foreach ( $rules as $order => [ $selectorList, $body ] ) {
                $own = $declared($body, $property);
                if ( null === $own ) {
                    continue;
                }
                foreach ( explode(',', $selectorList) as $selector ) {
                    $selector = trim($selector);
                    if ( '' === $selector || preg_match('/:(?:hover|focus|active|visited)|::/', $selector) ) {
                        continue;
                    }
                    $parsed = CssSelectorMatcher::parse($selector);
                    if ( ! CssSelectorMatcher::matches($element, $parsed)['matches'] ) {
                        continue;
                    }
                    $rank = array_merge(CssSelectorMatcher::specificityCounts($parsed), array( $order ));
                    if ( null === $winner || $rank > $winner[0] ) {
                        $winner = array( $rank, $own );
                    }
                }
            }
            $inline = $declared($element->getAttribute('style'), $property);
            if ( null !== $inline ) {
                $winner = array( array(), $inline );
            }
            if ( null !== $winner && 'inherit' !== strtolower($winner[1]) ) {
                $value = $resolve($winner[1]);
            }
        }
        $values[] = $value;
    }

    return $values;
};

// 2. The paragraphs render the source font, size and line height at desktop and mobile.
$sources = array(
    'article' => array( 1280 => array( 'font-family' => 'georgia,serif', 'font-size' => '20px', 'line-height' => '1.85' ), 390 => array( 'font-size' => '19px' ) ),
    'aside' => array( 1280 => array( 'font-family' => 'georgia,serif', 'font-size' => '15px', 'line-height' => '1.5' ), 390 => array( 'font-size' => '15px' ) ),
);
foreach ( $sources as $container => $widths ) {
    foreach ( $widths as $width => $expectations ) {
        foreach ( $expectations as $property => $expected ) {
            foreach ( $rendered($container, $property, $width) as $index => $value ) {
                if ( $expected !== $value ) {
                    $failures[] = "{$container} paragraph {$index} renders the source {$property} {$expected} at {$width}px, got {$value}";
                }
            }
        }
    }
}
// 3. An editor's group font reaches the paragraphs.
foreach ( array_keys($sources) as $container ) {
    foreach ( $rendered($container, 'font-family', 1280, 'font-family:monospace') as $index => $value ) {
        if ( 'monospace' !== $value ) {
            $failures[] = "{$container} paragraph {$index} follows the group font monospace, got {$value}";
        }
    }
}
// 4. The author rules keep their font, which a detached part still inherits.
$kept = array();
foreach ( $stylesheets as $stylesheet ) {
    foreach ( $rulesAt($stylesheet, 1280) as [ $selectorList, $body ] ) {
        foreach ( array( 'font-family', 'font-size', 'line-height' ) as $property ) {
            $value = $declared($body, $property);
            if ( null !== $value ) {
                $kept[ trim($selectorList) ][ $property ] = $value;
            }
        }
    }
}
foreach ( array( '.article-body', '.note', '.callout' ) as $selector ) {
    if ( ! isset($kept[ $selector ]['font-family']) ) {
        $failures[] = "the {$selector} rule keeps its font family: " . json_encode($kept[ $selector ] ?? null);
    }
}
// 5. A capture's rule match table compiles the author selectors to engine
// classes (`.article-body a` and its `:hover` arm share one `.be-m-…` class on
// each link): the container still owns its font and the colour its links take
// through it.
$capturedCss = '.article-body{font:20px/1.85 Georgia,serif}.article-body a{color:#772f3b}.article-body a:hover{color:#192b2b}';
$captured = '<!doctype html><html data-blocks-engine-node-id="n0"><head><style data-blocks-engine-node-id="n1">' . $capturedCss . '</style></head>'
    . '<body data-blocks-engine-node-id="n2"><article class="article-body" data-blocks-engine-node-id="n3"><p data-blocks-engine-node-id="n4">One <a href="/a" data-blocks-engine-node-id="n5">link</a>.</p>'
    . '<p data-blocks-engine-node-id="n6">Two <a href="/b" data-blocks-engine-node-id="n7">links</a>.</p></article></body></html>';
$nodes = array();
foreach ( array( 'n0', 'n1', 'n2', 'n3', 'n4', 'n5', 'n6', 'n7' ) as $id ) {
    $nodes[ $id ] = array( 'children' => array(), 'viewports' => array( 'desktop' => array( 'border_box' => array( 'x' => 0, 'y' => 0, 'width' => 10, 'height' => 10 ), 'used_styles' => array() ) ) );
}
$table = array( 'schema' => BoxTree::RULE_MATCHES_SCHEMA, 'sheets' => array( array( 'owner' => 'n1', 'inline' => 0 ) ), 'rules' => array(), 'viewports' => array( 'desktop' => array() ) );
$capturedRules = array(
    array( array( 'text' => '.article-body' ), array( 'n3' ) ),
    array( array( 'text' => '.article-body a' ), array( 'n5', 'n7' ) ),
    array( array( 'text' => '.article-body a:hover', 'matched_as' => '.article-body a', 'state' => array( 'hover' ) ), array( 'n5', 'n7' ) ),
);
foreach ( $capturedRules as $index => [ $selector, $matched ] ) {
    $table['rules'][] = array( 'sheet' => 0, 'path' => array( $index ), 'selector' => $selector['text'], 'selectors' => array( $selector ) );
    $table['viewports']['desktop'][] = array( $matched );
}
$tree = array( 'schema' => BoxTree::SCHEMA, 'source_path' => 'index.html', 'viewports' => array( 'desktop' => array( 'width' => 1440, 'height' => 900 ) ), 'nodes' => $nodes, 'rule_matches' => $table );
$compiled = (new HtmlTransformer())->transform($captured, array( 'box_tree' => $tree ))->toArray();
$compiledCss = implode('', array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $compiled['assets'] ?? array()));
if ( ! str_contains($compiledCss, '.be-m-') || ! preg_match('/<!--\s*wp:group\s+(\{(?:(?!-->).)*"className":"article-body(?:(?!-->).)*\})\s*-->/s', (string) $compiled['serialized_blocks'], $compiledGroup) ) {
    throw new RuntimeException('The captured article compiles its selectors and imports as core/group: ' . $compiled['serialized_blocks'] . "\n" . $compiledCss);
}
$compiledAttrs = (array) json_decode($compiledGroup[1], true);
if ( 'Georgia,serif' !== ($compiledAttrs['style']['typography']['fontFamily'] ?? null) ) {
    $failures[] = 'through compiled selectors the group still carries its font family: ' . $compiledGroup[1];
}
if ( '#772f3b' !== ($compiledAttrs['style']['elements']['link']['color']['text'] ?? null) || str_contains($compiledCss, 'color:#772f3b') || ! str_contains($compiledCss, ':hover{color:#192b2b}') ) {
    $failures[] = 'through compiled selectors the group owns its links\' colour and the rule yields it: ' . $compiledGroup[1] . "\n" . $compiledCss;
}

if ( array() !== $failures ) {
    fwrite(STDERR, "FAIL group-owns-own-font\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}

echo "PASS group-owns-own-font\n";
