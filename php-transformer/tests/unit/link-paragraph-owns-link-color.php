<?php
declare(strict_types=1);

/**
 * A brand link coloured by its own class rule (`.nav .brand{color:#fff}`)
 * imports as a paragraph made from that link. The paragraph owns the link's
 * colour on its link colour control (`style.elements.link.color.text`), and
 * the author rule yields that colour, so an editor's link colour on the
 * paragraph reaches the link text. Other links keep their own rules.
 *
 * The rendered colour is checked with a small cascade over the compiled
 * stylesheets plus the rule core's elements support prints for the paragraph
 * (`.wp-elements-* a:where(:not(.wp-element-button))`), placed before the
 * theme's stylesheets, the order least favourable to the block control.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;

$css = 'body{color:#0e1a1c;background:#f5f3ee}a{color:inherit;text-decoration:none}'
    . '.nav{display:flex;align-items:center;justify-content:space-between;padding:10px 22px;background:#0e1a1c}'
    . '.nav .brand{font-weight:600;font-size:19px;color:#fff}'
    . '.nav .links{display:flex;gap:30px}.nav .links a{color:#eee}';
$html = '<!doctype html><html><head><style>' . $css . '</style></head><body>'
    . '<nav class="nav"><a class="brand" href="#">Placeholder Name</a>'
    . '<div class="links"><a href="#one">One</a><a href="#two">Two</a></div></nav>'
    . '<main><h1>Title</h1><p>Body copy.</p></main></body></html>';

$result = (new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray();
$blocks = (string) ($result['serialized_blocks'] ?? '');
$stylesheet = '';
foreach ( ($result['assets'] ?? array()) as $asset ) {
    if ( str_ends_with((string) ($asset['path'] ?? ''), '.css') ) {
        $stylesheet .= (string) ($asset['content'] ?? '');
    }
}

$failures = array();

if ( ! preg_match('/<!--\s*wp:paragraph\s+(\{(?:(?!-->).)*\})\s*-->\s*<p\b[^>]*>\s*<a class="brand"/s', $blocks, $paragraphMatch) ) {
    throw new RuntimeException('The brand link imports as a paragraph holding the link: ' . $blocks);
}
$paragraph = (array) json_decode($paragraphMatch[1], true);

// 1. The paragraph owns the link's colour on its link colour control.
$owned = strtolower((string) ($paragraph['style']['elements']['link']['color']['text'] ?? ''));
if ( '#fff' !== $owned ) {
    $failures[] = 'the brand paragraph carries the link colour #fff as style.elements.link.color.text: ' . $paragraphMatch[1];
}
// Core's save() marks a block with a link colour; without it the block is invalid.
if ( ! preg_match('/<p class="[^"]*\bhas-link-color\b[^"]*"[^>]*>\s*<a class="brand"/', $blocks) ) {
    $failures[] = 'the saved paragraph markup carries has-link-color';
}

/** Top-level `selector{declarations}` rules; at-rule blocks are skipped. */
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

/** The colour the brand link text renders with the paragraph's link colour `$linkColor`. */
$renderedBrandColor = static function (string $linkColor) use ($blocks, $rules): string {
    $probe = array( array( '.wp-elements-probe a:where(:not(.wp-element-button))', 'color:' . $linkColor ) );
    $markup = (string) preg_replace('/<!--.*?-->/s', '', $blocks);
    $document = new DOMDocument();
    $document->loadHTML('<html><body>' . $markup . '</body></html>', LIBXML_NOERROR);
    $anchor = null;
    foreach ( $document->getElementsByTagName('a') as $candidate ) {
        if ( $candidate instanceof DOMElement && str_contains(' ' . $candidate->getAttribute('class') . ' ', ' brand ') ) {
            $anchor = $candidate;
        }
    }
    if ( ! $anchor instanceof DOMElement || ! $anchor->parentNode instanceof DOMElement ) {
        throw new RuntimeException('The brand link renders: ' . $markup);
    }
    $anchor->parentNode->setAttribute('class', $anchor->parentNode->getAttribute('class') . ' wp-elements-probe');
    $chain = array();
    for ( $node = $anchor; $node instanceof DOMElement; $node = $node->parentNode ) {
        array_unshift($chain, $node);
    }
    $color = '';
    foreach ( $chain as $element ) {
        $winner = null;
        foreach ( array_merge($probe, $rules) as $order => [ $selectorList, $body ] ) {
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
                $rank = array_merge(array( $important ? 1 : 0 ), array_values(CssSelectorMatcher::specificityCounts($parsed)), array( $order ));
                if ( null === $winner || $rank > $winner[0] ) {
                    $winner = array( $rank, $value );
                }
            }
        }
        if ( preg_match('/(?:^|;)\s*color\s*:\s*([^;]+)/', $element->getAttribute('style'), $inline) && (null === $winner || 0 === $winner[0][0]) ) {
            $winner = array( array( 0 ), trim($inline[1]) );
        }
        if ( null !== $winner && ! in_array(strtolower($winner[1]), array( 'inherit', 'unset' ), true) ) {
            $color = strtolower((string) preg_replace('/^var\([^,]+,\s*([^)]+)\)$/', '$1', $winner[1]));
        }
    }

    return $color;
};

// 2. The brand link renders the source colour.
$resting = $renderedBrandColor('#fff');
if ( '#fff' !== $resting ) {
    $failures[] = 'the brand link rests at the source colour #fff, got ' . $resting;
}
// 3. An editor's link colour on the paragraph reaches the brand link.
$edited = $renderedBrandColor('#0b1c10');
if ( '#0b1c10' !== $edited ) {
    $failures[] = 'the brand link follows the paragraph link colour #0b1c10, got ' . $edited;
}
// 4. The menu links' own rule keeps its colour.
if ( ! preg_match('/\.links a\{color:#eee\}|navigation-link-color[^{]*\{[^}]*color:#eee/', $stylesheet . $blocks) && ! str_contains($blocks, '"customTextColor":"#eee"') ) {
    $failures[] = 'the menu links keep their own colour #eee';
}

// 5. A rule shared with other text yields the colour for the owned link only,
// and a stylesheet linked with media="all" is as unconditional as one without.
$shared = 'body{color:#212121}.more{color:#7f5d68;font-weight:600}.dark{background:#201820}'
    . '.dark .more,.dark .tag{color:#f0c7d2;letter-spacing:1px}.dark .more:hover{color:#fff5e9}';
$page = '<main><section class="dark"><div><h2>Title</h2><a class="more" href="/a">See all</a></div><p class="tag">Label</p></section></main>';
foreach ( array( 'no media' => '', 'media="all"' => ' media="all"', 'media="ALL"' => ' media="ALL"', 'media="screen"' => ' media="screen"' ) as $case => $media ) {
    $compiled = (new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => array(
        'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="s.css"' . $media . '></head><body>' . $page . '</body></html>',
        's.css' => $shared,
    ) ))->toArray();
    $sheet = '';
    foreach ( ($compiled['assets'] ?? array()) as $asset ) {
        if ( str_ends_with((string) ($asset['path'] ?? ''), '.css') ) {
            $sheet .= (string) ($asset['content'] ?? '');
        }
    }
    preg_match_all('/([^{}]*)\{([^{}]*)\}/', $sheet, $found, PREG_SET_ORDER);
    $colors = static fn (string $class, string $color): array => array_filter($found, static fn (array $rule): bool =>
        str_contains($rule[2], 'color:' . $color) && str_contains($rule[1], $class));
    if ( ('media="screen"' === $case) === (array() === $colors('.more', '#f0c7d2')) ) {
        $failures[] = "$case: the resting link colour yields exactly when its stylesheet always applies: $sheet";
    }
    if ( array() === $colors('.more:hover', '#fff5e9') ) {
        $failures[] = "$case: the link keeps its hover colour: $sheet";
    }
    if ( ! preg_match('/\.more[^{}]*\{[^}]*letter-spacing:1px/', $sheet) ) {
        $failures[] = "$case: the link keeps the shared rule's other declarations: $sheet";
    }
    if ( array() === $colors('.dark', '#f0c7d2') ) {
        $failures[] = "$case: the label sharing the rule keeps its colour: $sheet";
    }
}

if ( array() !== $failures ) {
    fwrite(STDERR, "FAIL link-paragraph-owns-link-color\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}

echo "PASS link-paragraph-owns-link-color\n";
