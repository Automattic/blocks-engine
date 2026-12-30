<?php
declare(strict_types=1);

/**
 * A link in a header that inherits its colour (`a{color:inherit}`) imports as
 * a synthetic paragraph standing in for the link's parent. A colour declared
 * between the link and the header becomes the paragraph's native text colour.
 * One declared by the header or the page is passed on, because another page
 * can give the shared header another colour. The link keeps inheriting, so an
 * editor's text colour on the paragraph reaches the link text. Restating the resolved colour on the link (`p.carrier>a{color:#131310}`)
 * would leave the link painted by a stylesheet no block control owns.
 *
 * The rendered colour is checked with a small cascade over the compiled
 * stylesheets and the saved block markup.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;

$failures = array();
foreach ( array( 'body{color:#131310}p{color:#999}' => false, '.shell{color:#131310}' => true ) as $colorRule => $native ) {
$html = '<!doctype html><html><head><style>' . $colorRule . 'a{color:inherit}'
    . '.brand{display:flex;align-items:flex-start}.wordmark{font-weight:700}</style></head><body>'
    . '<header class="masthead"><div class="shell"><a class="brand" href="/"><span class="wordmark">PLEIN SUD</span></a></div></header>'
    . '<main><p>Body copy.</p></main></body></html>';

$result = (new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray();
$blocks = (string) ($result['serialized_blocks'] ?? '');
$stylesheet = '';
foreach ( ($result['assets'] ?? array()) as $asset ) {
    if ( str_ends_with((string) ($asset['path'] ?? ''), '.css') ) {
        $stylesheet .= (string) ($asset['content'] ?? '');
    }
}


if ( ! preg_match('/<!--\s*wp:paragraph\s+(\{(?:(?!-->).)*blocks-engine-synthetic-header-anchor-(?:(?!-->).)*\})\s*-->/s', $blocks, $paragraphMatch) ) {
    throw new RuntimeException('The header link imports as a synthetic header anchor paragraph: ' . $blocks);
}
$paragraph = (array) json_decode($paragraphMatch[1], true);

// 1. The paragraph owns only a colour declared inside the header.
$owned = (string) ($paragraph['style']['color']['text'] ?? '');
if ( $native !== ('#131310' === strtolower($owned) || isset($paragraph['textColor'])) ) {
    $failures[] = $colorRule . ' decides whether the header link paragraph owns the colour: ' . $paragraphMatch[1];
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

/** The colour the wordmark text renders when the paragraph's text colour is `$paragraphColor` ('' keeps the saved one). */
$renderedTextColor = static function (string $paragraphColor) use ($blocks, $rules): string {
    $markup = (string) preg_replace('/<!--.*?-->/s', '', $blocks);
    $document = new DOMDocument();
    $document->loadHTML('<html><body>' . $markup . '</body></html>', LIBXML_NOERROR);
    $anchor = $document->getElementsByTagName('a')->item(0);
    if ( ! $anchor instanceof DOMElement ) {
        throw new RuntimeException('The header link renders: ' . $markup);
    }
    $carrier = $anchor->parentNode;
    if ( '' !== $paragraphColor && $carrier instanceof DOMElement ) {
        $style = (string) preg_replace('/(?:^|;)\s*color\s*:[^;]*/', '', $carrier->getAttribute('style'));
        $carrier->setAttribute('style', trim($style . ';color:' . $paragraphColor, ';'));
        $carrier->setAttribute('class', $carrier->getAttribute('class') . ' has-text-color');
    }
    $leaf = $anchor;
    while ( $leaf->firstChild instanceof DOMElement ) {
        $leaf = $leaf->firstChild;
    }
    $chain = array();
    for ( $node = $leaf; $node instanceof DOMElement; $node = $node->parentNode ) {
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
            $color = strtolower((string) preg_replace('/^var\([^,]+,\s*([^)]+)\)$/', '$1', $winner[1]));
        }
    }

    return $color;
};

// 2. The link text renders the source colour.
$resting = $renderedTextColor('');
if ( '#131310' !== $resting ) {
    $failures[] = 'the header link text rests at the source colour #131310, got ' . $resting;
}
// 3. An editor's text colour on the paragraph reaches the link text.
$edited = $renderedTextColor('#0b1c10');
if ( '#0b1c10' !== $edited ) {
    $failures[] = 'the header link text follows the paragraph text colour #0b1c10, got ' . $edited;
}
}

if ( array() !== $failures ) {
    fwrite(STDERR, "FAIL header-anchor-paragraph-owns-inherited-color\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}

echo "PASS header-anchor-paragraph-owns-inherited-color\n";
