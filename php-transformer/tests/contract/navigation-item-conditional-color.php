<?php
declare(strict_types=1);

/**
 * A colour the engine carries for a navigation item follows the source's
 * conditional colours (Automattic/blocks-engine#9658). A menu white on a dark
 * phone panel and black on a white desktop bar keeps both colours on every
 * item, submenu parents included.
 *
 * The winning colour is computed with a small cascade over the compiled
 * stylesheets, on the markup core renders, at a phone and a desktop width.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

const PHONE = 500;
const DESKTOP = 1200;

$failures = array();
$check = static function (mixed $expected, mixed $actual, string $message) use (&$failures): void {
    if ( $expected !== $actual ) {
        $failures[] = $message . ': expected ' . json_encode($expected) . ', got ' . json_encode($actual);
    }
};

$page = static function (string $css, string $current = ''): string {
    $item = static fn (string $slug, string $label, string $sub = ''): string => '<li class="' . trim($slug . ($slug === $current ? ' current' : '')) . '"><a href="' . $slug . '.html"'
        . ($slug === $current ? ' aria-current="page"' : '') . '>' . $label . '</a>' . $sub . '</li>';
    $sub = static fn (string $name): string => '<ul class="sub"><li><a href="' . $name . '-a.html">' . $name . ' A</a></li><li><a href="' . $name . '-b.html">' . $name . ' B</a></li></ul>';

    return '<!doctype html><html><head><title>' . ($current ?: 'Page') . '</title><style>'
        . 'body{margin:0}a{color:#8e7242}.row{display:flex;justify-content:space-between}.menu ul{list-style:none;margin:0;padding:0;display:flex}'
        . '.menu li{position:relative}.menu .sub{display:none;position:absolute}.menu a{padding:10px;display:block}' . $css . '</style></head><body>'
        . '<header><div class="row"><a href="/">Brand name</a><div class="menu"><nav aria-label="Main"><ul>'
        . $item('index', 'Home') . $item('services', 'Services', $sub('services')) . $item('company', 'Company', $sub('company')) . $item('about', 'About')
        . '</ul></nav></div></div></header><main><h1>' . ($current ?: 'Page') . '</h1><p>Body of ' . $current . '</p></main></body></html>';
};

/** @return array{blocks: string, css: string} */
$compile = static function (string $css) use ($page): array {
    $result = (new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $page($css) ) ))->toArray();
    $early = $late = '';
    foreach ( $result['assets'] as $asset ) {
        if ( str_ends_with((string) $asset['path'], '.css') ) {
            str_contains((string) $asset['path'], 'after-author') ? $late .= $asset['content'] : $early .= $asset['content'];
        }
    }

    return array( 'blocks' => (string) $result['serialized_blocks'], 'css' => $early . $late );
};

/** @return list<array{string, string}> The rules that apply at a width, in order. */
$rulesAt = static function (string $css, int $width) use (&$rulesAt): array {
    $css = (string) preg_replace('~/\*.*?\*/~s', '', $css);
    $rules = array();
    for ( $offset = 0; false !== ( $open = strpos($css, '{', $offset) ); $offset = $end + 1 ) {
        for ( $depth = 1, $end = $open + 1; $end < strlen($css); ++$end ) {
            $depth += array( '{' => 1, '}' => -1 )[$css[$end]] ?? 0;
            if ( 0 === $depth ) {
                break;
            }
        }
        $prelude = trim(substr($css, $offset, $open - $offset));
        $body = substr($css, $open + 1, $end - $open - 1);
        if ( ! str_starts_with($prelude, '@') ) {
            $rules[] = array( $prelude, $body );
            continue;
        }
        preg_match_all('/\((min|max)-width:\s*([\d.]+)px\)/', $prelude, $limits, PREG_SET_ORDER);
        $applies = str_starts_with($prelude, '@media') && array() !== $limits;
        foreach ( $limits as $limit ) {
            $applies = $applies && ( 'min' === $limit[1] ? $width >= (float) $limit[2] : $width <= (float) $limit[2] );
        }
        if ( $applies ) {
            array_push($rules, ...$rulesAt($body, $width));
        }
    }

    return $rules;
};

/**
 * The colour each top-level link shows.
 *
 * @return array<string, string>
 */
$colors = static function (string $blocks, string $css, int $width, string $hovered = '', string $current = '', string $navigation = '') use ($rulesAt): array {
    $navigation = '' !== $navigation ? $navigation : $blocks;
    preg_match('/<!-- wp:navigation (\{.*?\}) \/?-->/', $navigation, $host);
    $host = json_decode($host[1] ?? '{}', true);
    $list = '';
    preg_match_all('/<!-- (\/)?wp:navigation-(link|submenu)(?: (\{.*?\}))? (\/)?-->/', $blocks, $tokens, PREG_SET_ORDER);
    $depth = 0;
    foreach ( $tokens as $token ) {
        if ( '/' === $token[1] ) {
            $list .= '</ul></li>';
            --$depth;
            continue;
        }
        $attrs = json_decode($token[3], true);
        $isCurrent = $current === $attrs['label'];
        $list .= '<li class="wp-block-navigation-item wp-block-navigation-' . $token[2] . ( $isCurrent ? ' current-menu-item ' : ' ' ) . htmlspecialchars($attrs['className'] ?? '') . '">'
            . '<a class="wp-block-navigation-item__content"' . ( 0 === $depth ? ' data-top="1"' : '' ) . ( $isCurrent ? ' aria-current="page"' : '' ) . ' href="#">' . $attrs['label'] . '</a>';
        if ( 'submenu' === $token[2] ) {
            $list .= '<ul class="wp-block-navigation__submenu-container">';
            ++$depth;
        } else {
            $list .= '</li>';
        }
    }
    $owned = $host['customTextColor'] ?? $host['style']['color']['text'] ?? '';
    $document = new DOMDocument();
    @$document->loadHTML('<body><header><div class="row"><div class="menu"><nav class="wp-block-navigation ' . htmlspecialchars($host['className'] ?? '') . '"' . ( '' === $owned ? '' : ' style="color:' . $owned . '"' ) . '>'
        . '<ul class="wp-block-navigation__container">' . $list . '</ul></nav></div></div></header></body>');
    $rules = $rulesAt('.wp-block-navigation .wp-block-navigation-item__content.wp-block-navigation-item__content{color:inherit}' . $css, $width);
    $properties = array();
    foreach ( $rules as [ $selector, $body ] ) {
        if ( ':root' === $selector && preg_match_all('/(--[\w-]+)\s*:\s*([^;]+)/', $body, $pairs, PREG_SET_ORDER) ) {
            $properties = array_replace($properties, array_column($pairs, 2, 1));
        }
    }
    $declared = static function (DOMElement $element, bool $hover) use ($rules): string {
        $winner = null;
        foreach ( $rules as $order => [ $list, $body ] ) {
            if ( ! preg_match_all('/(?:^|;)\s*color\s*:\s*([^;]+)/', $body, $values) ) {
                continue;
            }
            $value = trim((string) end($values[1]));
            $important = str_contains($value, '!important');
            foreach ( CssStylesheetTransformer::splitSelectorList($list) ?? array() as $selector ) {
                if ( $hover && str_contains($selector, ':not(:hover)') ) {
                    continue;
                }
                $selector = (string) preg_replace('/:not\(:(?:hover|focus|focus-visible|active)\)/', '', trim($selector));
                // A hovered link matches `:hover`, which weighs as a class.
                $states = $hover ? substr_count($selector, ':hover') : 0;
                $selector = $hover ? str_replace(':hover', '', $selector) : $selector;
                if ( preg_match('/:(?:hover|focus|active|visited)|::/', $selector) ) {
                    continue;
                }
                $parsed = CssSelectorMatcher::parse($selector);
                if ( ! ( CssSelectorMatcher::matches($element, $parsed)['matches'] ?? false ) ) {
                    continue;
                }
                [ $ids, $classes, $types ] = array_values(CssSelectorMatcher::specificityCounts($parsed));
                $rank = array( (int) $important, $ids, $classes + $states, $types, $order );
                if ( null === $winner || $rank > $winner[0] ) {
                    $winner = array( $rank, trim(str_replace('!important', '', $value)) );
                }
            }
        }
        if ( preg_match('/color:([^;]+)/', $element->getAttribute('style'), $inline) && ( null === $winner || 0 === $winner[0][0] ) ) {
            return $inline[1];
        }

        return $winner[1] ?? 'inherit';
    };
    $shown = array();
    foreach ( $document->getElementsByTagName('a') as $link ) {
        if ( ! $link->hasAttribute('data-top') ) {
            continue;
        }
        $color = 'inherit';
        for ( $node = $link; 'inherit' === $color && $node instanceof DOMElement; $node = $node->parentNode ) {
            $color = $declared($node, $hovered === $link->textContent);
        }
        while ( preg_match('/^var\((--[\w-]+)(?:,(.+))?\)$/', $color, $reference) && null !== ( $value = $properties[$reference[1]] ?? $reference[2] ?? null ) ) {
            $color = trim($value);
        }
        $shown[$link->textContent] = $color;
    }

    return $shown;
};
$all = static fn (string $color, array $other = array()): array => array_replace(array_fill_keys(array( 'Home', 'Services', 'Company', 'About' ), $color), $other);
$marker = static function (string $blocks, string $label): string {
    preg_match_all('/<!-- wp:navigation-submenu (\{.*?\}) -->/', $blocks, $submenus);
    foreach ( $submenus[1] as $attrs ) {
        if ( $label === json_decode($attrs, true)['label'] && preg_match('/blocks-engine-navigation-link-color-[a-f0-9]{64}/', $attrs, $class) ) {
            return $class[0];
        }
    }

    return '';
};

// 1. Two submenu parents share the phone colour but differ on desktop, and
// hover keeps the source's colour at both widths.
$sources = array(
    'min-width' => '.menu a{color:#fff}@media(min-width:992px){.menu a{color:#000}.menu .company>a{color:#00f}}.menu a:hover,.menu .company>a:hover{color:#f00}',
    'max-width' => '.menu a{color:#000}.menu .company>a{color:#00f}@media(max-width:991px){.menu a,.menu .company>a{color:#fff}}.menu a:hover,.menu .company>a:hover{color:#f00}',
);
foreach ( $sources as $name => $source ) {
    [ 'blocks' => $blocks, 'css' => $css ] = $compile($source);
    $check($all('#fff'), $colors($blocks, $css, PHONE), $name . ' source, phone');
    $check($all('#000', array( 'Company' => '#00f' )), $colors($blocks, $css, DESKTOP), $name . ' source, desktop');
    foreach ( array( PHONE, DESKTOP ) as $width ) {
        foreach ( array( 'Services', 'Company' ) as $hovered ) {
            $check('#f00', $colors($blocks, $css, $width, $hovered)[$hovered], $name . ' source, ' . $hovered . ' hovered at ' . $width);
        }
    }
    $check(false, $marker($blocks, 'Services') === $marker($blocks, 'Company'), $name . ' source: items with different conditional colours have their own rule');
}
// 2. Items that agree on every colour share one rule.
[ 'blocks' => $blocks ] = $compile('.menu a{color:#fff}@media(min-width:992px){.menu a{color:#000}}');
$check(true, '' !== $marker($blocks, 'Services') && $marker($blocks, 'Services') === $marker($blocks, 'Company'), 'items with the same conditional colours share a rule');

// 3. A colour without conditions keeps its marker class and its single rule,
// as does one whose condition states a value that cannot be resolved.
$plain = 'blocks-engine-navigation-link-color-' . hash('sha256', "#fff\0" . 0);
foreach ( array( '', '@media(min-width:992px){.menu a{color:var(--missing)}}', '@media print{.menu a{color:#000}}' ) as $condition ) {
    [ 'blocks' => $blocks, 'css' => $css ] = $compile('.menu a{color:#fff}' . $condition);
    $check($plain, $marker($blocks, 'Services'), 'unconditional marker with "' . $condition . '"');
    preg_match_all('/[^{}]*' . $plain . '[^{}]*\{[^{}]*\}/', $css, $rules);
    $check(array( '.wp-block-navigation .wp-block-navigation-item.' . $plain . '>.wp-block-navigation-item__content{color:#fff}' ), array_map('trim', $rules[0]), 'unconditional rule with "' . $condition . '"');
}

// 4. Custom properties: read under a condition, and redefined under one.
foreach ( array(
    'conditional value' => ':root{--dark:#123456}.menu a{color:#fff}@media(min-width:992px){.menu a{color:var(--dark)}}',
    'conditional definition' => ':root{--link:#fff}@media(min-width:992px){:root{--link:#123456}}.menu a{color:var(--link)}',
    'definition restated last' => ':root{--link:#fff}@media(min-width:992px){:root{--link:#777}}@media(min-width:300px){:root{--link:#fff}}@media(min-width:992px){:root{--link:#123456}}.menu a{color:var(--link)}',
    'definition through another' => ':root{--ink:#fff;--link:var(--ink)}@media(min-width:992px){:root{--ink:#123456}}.menu a{color:var(--link)}',
) as $name => $source ) {
    [ 'blocks' => $blocks, 'css' => $css ] = $compile($source);
    foreach ( array( PHONE => '#fff', DESKTOP => '#123456' ) as $width => $expected ) {
        $shown = $colors($blocks, $css, $width);
        $check(array( $expected, $expected ), array( $shown['Services'], $shown['Company'] ), $name . ' at ' . $width);
    }
}

// 5. Routes that differ only in their current item share one header, whose
// resting and current colours both follow the breakpoint.
$source = '.menu a{color:#fff}.menu .current>a{color:#fa0}@media(min-width:992px){.menu a{color:#000}.menu .current>a{color:#0a0}}';
$files = array();
foreach ( array( 'index', 'services', 'about' ) as $slug ) {
    $files[$slug . '.html'] = $page($source, $slug);
}
$plan = (new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => $files ))->toWordPressSitePlanView()['wordpress_site_plan'];
$headers = array_values(array_filter($plan['template_parts'], static fn (array $part): bool => 'header' === $part['area']));
$check(array( 1, 1 ), array( count($headers), count($plan['menus']) ), 'one header and one menu across routes');
$css = '';
foreach ( $plan['assets'] as $asset ) {
    $css .= 'css' === ( $asset['kind'] ?? '' ) ? $asset['content'] : '';
}
foreach ( array( 'Home', 'Services', 'About' ) as $current ) {
    foreach ( array( PHONE => array( '#fff', '#fa0' ), DESKTOP => array( '#000', '#0a0' ) ) as $width => [ $rest, $active ] ) {
        $check($all($rest, array( $current => $active )), $colors($plan['menus'][0]['block_markup'], $css, $width, '', $current, $headers[0]['canonical_block_markup']), $current . ' current at ' . $width);
    }
}

// 6. A menu whose navigation block owns the links' shared colour.
$share = '.share{display:flex;gap:12px}.pill{color:#fff}@media(min-width:992px){.pill{color:#000}}';
$result = (new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => '<!doctype html><html><head><style>' . $share . '</style></head><body><main><h1>Post</h1><nav aria-label="Share" class="share">'
    . '<a class="pill" href="https://a.example/">Home</a><a class="pill" href="https://b.example/">Services</a><a class="pill" href="https://c.example/">Company</a><a class="pill" href="https://d.example/">About</a></nav><p>Text.</p></main></body></html>' ) ))->toArray();
$css = '';
foreach ( $result['assets'] as $asset ) {
    $css .= str_ends_with((string) $asset['path'], '.css') ? $asset['content'] : '';
}
$check(1, preg_match('/<!-- wp:navigation \{[^\n]*?(?:customTextColor|"text":"#fff")/', $result['serialized_blocks']), 'the navigation owns the shared colour');
$check($all('#fff'), $colors($result['serialized_blocks'], $css, PHONE), 'owned colour, phone');
$check($all('#000'), $colors($result['serialized_blocks'], $css, DESKTOP), 'owned colour, desktop');

if ( array() !== $failures ) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

echo "navigation-item-conditional-color: ok\n";
