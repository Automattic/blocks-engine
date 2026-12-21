<?php
declare(strict_types=1);

/**
 * A menu whose links all paint one resting colour from their own class
 * (`.button.secondary{color:var(--ink)}`) imports with that colour on
 * core/navigation, the block that has a text colour control. Its links rest at
 * the navigation's colour, so they render as the source did and recolour when
 * an editor changes the navigation's text colour; hover keeps the source's
 * colour (Automattic/blocks-engine#7941). On the site, a palette colour is
 * the navigation's `textColor` preset.
 *
 * The rendered colour is checked with a small cascade over the compiled
 * stylesheets plus core's navigation rule, on the markup core renders for the
 * navigation and its links, at rest and with the link hovered.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$css = ':root{--ink:#192b2b;--wine:#772f3b;--line:#d9dcd2}body{color:var(--ink)}a{color:inherit}a:hover{color:var(--wine)}'
    . '.button{display:inline-flex;background:var(--ink);color:white;padding:12px 23px;text-decoration:none;border:1px solid var(--ink);font-size:14px}'
    . '.button:hover{background:var(--wine);color:white}'
    . '.button.secondary{background:transparent;color:var(--ink);border-color:var(--line)}'
    . '.button.secondary:hover{border-color:var(--wine);color:var(--wine)}'
    . '.hero-actions{display:flex;gap:12px;flex-wrap:wrap;margin:30px 0 0}';
$html = '<!doctype html><html><head><style>' . $css . '</style></head><body><main class="article-wrap"><h1>Post</h1>'
    . '<nav aria-label="Share this post" class="share-quick hero-actions">'
    . '<a class="button secondary" href="https://x.com/intent/tweet">Post on X</a>'
    . '<a class="button secondary" href="https://www.facebook.com/sharer/sharer.php">Facebook</a>'
    . '<a class="button secondary" href="https://www.linkedin.com/sharing/share-offsite/">LinkedIn</a>'
    . '</nav><p>Body text.</p></main></body></html>';

$result = (new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray();
$blocks = (string) ($result['serialized_blocks'] ?? '');

$stylesheets = array();
$late = array();
foreach ( ($result['assets'] ?? array()) as $asset ) {
    if ( ! str_ends_with((string) ($asset['path'] ?? ''), '.css') ) {
        continue;
    }
    if ( str_contains((string) $asset['path'], 'after-author') ) {
        $late[] = (string) ($asset['content'] ?? '');
    } else {
        $stylesheets[] = (string) ($asset['content'] ?? '');
    }
}
// Core's own navigation stylesheet loads before the theme's.
$stylesheet = '.wp-block-navigation .wp-block-navigation-item__content.wp-block-navigation-item__content{color:inherit}'
    . implode('', $stylesheets) . implode('', $late);

if ( ! preg_match('/<!--\s*wp:navigation\s+(\{.*?\})\s*\/?-->/s', $blocks, $navigationMatch) ) {
    throw new RuntimeException('The menu imports as core/navigation: ' . $blocks);
}
$navigation = json_decode($navigationMatch[1], true);
preg_match_all('/<!--\s*wp:navigation-link\s+(\{.*?\})\s*\/-->/s', $blocks, $linkMatches);
$links = array_map(static fn (string $json): array => (array) json_decode($json, true), $linkMatches[1]);
if ( 3 > count($links) ) {
    throw new RuntimeException('Every source link imports as a navigation link: ' . $blocks);
}

$failures = array();

// 1. The navigation block owns the links' shared resting colour.
$owned = (string) ($navigation['customTextColor'] ?? $navigation['style']['color']['text'] ?? '');
if ( isset($navigation['textColor']) ) {
    $owned = 'var(--wp--preset--color--' . $navigation['textColor'] . ')';
}
if ( '' === $owned ) {
    $failures[] = 'core/navigation carries the shared link colour: ' . $navigationMatch[1];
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
$properties = $rootProperties($stylesheet);
$resolve = static function (string $value) use (&$resolve, $properties): string {
    $value = trim($value);
    if ( preg_match('/^var\(\s*(--[A-Za-z0-9_-]+)\s*(?:,\s*(.+))?\)$/s', $value, $var) ) {
        return isset($properties[ $var[1] ]) ? $resolve($properties[ $var[1] ]) : $resolve((string) ($var[2] ?? ''));
    }

    return strtolower($value);
};

/** Top-level `selector{declarations}` rules; at-rule blocks are skipped. */
$rules = array();
$depth = 0;
$start = 0;
$skip = false;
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

/**
 * The colour the rendered link's label resolves to, given the navigation's
 * rendered text colour (core prints a custom one inline and a preset as an
 * !important has-*-color class; inline stands in for both). A hovered link
 * hovers every ancestor too.
 *
 * @param array<string, mixed> $link
 */
$renderedColor = static function (array $link, string $navigationColor, bool $hovered = false) use ($rules, $resolve, $navigation): string {
    $document = new DOMDocument();
    $navigationStyle = '' === $navigationColor ? '' : ' style="color:' . htmlspecialchars($navigationColor) . '"';
    $navigationClass = trim((string) ($navigation['className'] ?? '') . ' wp-block-navigation' . ('' === $navigationColor ? '' : ' has-text-color'));
    $document->loadHTML(
        '<html><body><main class="article-wrap"><nav class="' . htmlspecialchars($navigationClass) . '"' . $navigationStyle . '>'
        . '<ul class="wp-block-navigation__container"><li class="' . htmlspecialchars(trim((string) ($link['className'] ?? '') . ' wp-block-navigation-item wp-block-navigation-link')) . '">'
        . '<a class="wp-block-navigation-item__content" href="#"><span class="wp-block-navigation-item__label">Link</span></a></li></ul></nav></main></body></html>',
        LIBXML_NOERROR
    );
    $color = '';
    foreach ( array( 'html', 'body', 'main', 'nav', 'ul', 'li', 'a', 'span' ) as $tag ) {
        $element = $document->getElementsByTagName($tag)->item(0);
        $winner = null;
        foreach ( $rules as $order => [ $selectorList, $body ] ) {
            if ( ! preg_match_all('/(?:^|;)\s*color\s*:\s*([^;]+)/', $body, $declarations) ) {
                continue;
            }
            $value = trim((string) end($declarations[1]));
            $important = (bool) preg_match('/!\s*important$/i', $value);
            $value = trim((string) preg_replace('/!\s*important$/i', '', $value));
            foreach ( explode(',', $selectorList) as $selector ) {
                if ( $hovered && str_contains($selector, ':not(:hover)') ) {
                    continue;
                }
                $selector = trim((string) preg_replace('/:not\(:(?:hover|focus|focus-visible|active)\)/', '', $selector));
                if ( $hovered ) {
                    $selector = str_replace(':hover', '', $selector);
                }
                if ( '' === $selector || preg_match('/:(?:hover|focus|active|visited)|::/', $selector) ) {
                    continue;
                }
                $parsed = CssSelectorMatcher::parse($selector);
                if ( ! CssSelectorMatcher::matches($element, $parsed)['matches'] ) {
                    continue;
                }
                $rank = array_merge(array( $important ? 1 : 0, 0 ), CssSelectorMatcher::specificityCounts($parsed), array( $order ));
                if ( null === $winner || $rank > $winner[0] ) {
                    $winner = array( $rank, $value );
                }
            }
        }
        $inline = $element->getAttribute('style');
        if ( preg_match('/color\s*:\s*([^;]+)/', $inline, $inlineColor) && (null === $winner || 0 === $winner[0][0]) ) {
            $winner = array( array( 0, 1 ), trim($inlineColor[1]) );
        }
        if ( null !== $winner && ! in_array(strtolower($winner[1]), array( 'inherit', 'unset' ), true) ) {
            $color = $resolve($winner[1]);
        }
    }

    return $color;
};

foreach ( $links as $index => $link ) {
    // 2. The link still renders the source's resting colour.
    $rendered = $renderedColor($link, $owned);
    if ( '#192b2b' !== $rendered ) {
        $failures[] = 'link ' . $index . ' rests at the source colour #192b2b, got ' . $rendered;
    }
    // 3. An editor's navigation colour reaches the link.
    $recoloured = $renderedColor($link, '#ff0000');
    if ( '#ff0000' !== $recoloured ) {
        $failures[] = 'link ' . $index . ' follows the navigation text colour #ff0000, got ' . $recoloured . ' (' . ($link['className'] ?? '') . ')';
    }
    // 4. Hover keeps the source's hover colour, whatever the navigation's.
    foreach ( array( $owned, '#ff0000' ) as $navigationColor ) {
        $hover = $renderedColor($link, $navigationColor, true);
        if ( '#772f3b' !== $hover ) {
            $failures[] = 'link ' . $index . ' hovers at the source colour #772f3b under navigation colour ' . $navigationColor . ', got ' . $hover;
        }
    }
}

// 5. On the site the owned colour is the palette's preset.
$plan = stripslashes((string) json_encode((new WordPressSitePlan())->fromCompilerResult($result), JSON_UNESCAPED_SLASHES));
preg_match('/<!-- wp:navigation \{(?:(?!-->).)*share-quick(?:(?!-->).)*-->/', $plan, $planNavigation);
if ( ! str_contains($planNavigation[0] ?? '', '"textColor":"contrast"') ) {
    $failures[] = 'the site plan binds the navigation colour to the contrast preset: ' . ($planNavigation[0] ?? '');
}

if ( array() !== $failures ) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

echo "navigation-owns-shared-link-color: passed\n";
