<?php
declare(strict_types=1);

/**
 * Container gap longhands survive conversion (Automattic/blocks-engine#8136).
 *
 * `row-gap` and `column-gap` set one axis each; `gap` sets both. A converted
 * container must keep the source's gap on each axis, whether the gap comes
 * from the inline style or an author rule, and whether the container becomes
 * a native core grid layout or a CSS-owned layout group.
 *
 * Each row compiles a container and resolves the row and column gap the
 * emitted stylesheets give the converted container block: rules whose selector is a
 * compound of the group's own classes (optionally under `:root`), with
 * `!important` above normal and later declarations winning within a tier.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$passes = 0;
$assert = static function (bool $ok, string $message, string $detail = '') use (&$failures, &$passes): void {
    if ( $ok ) {
        ++$passes;
        return;
    }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ( '' !== $detail ? ' - ' . $detail : '' ) . PHP_EOL);
};

/** @return list<string> */
$groupClasses = static function (array $blocks) use (&$groupClasses): array {
    foreach ( $blocks as $block ) {
        $classes = preg_split('/\s+/', trim((string) ( $block['attrs']['className'] ?? '' ))) ?: array();
        if ( in_array('box', $classes, true) ) {
            return $classes;
        }
        $found = $groupClasses(is_array($block['innerBlocks'] ?? null) ? $block['innerBlocks'] : array());
        if ( array() !== $found ) {
            return $found;
        }
    }

    return array();
};

/**
 * The row and column gap the emitted CSS gives an element carrying $classes.
 *
 * @param list<string> $classes
 * @return array{row: string, column: string}
 */
$resolvedGaps = static function (string $css, array $classes): array {
    $tiers = array( 'normal' => array(), 'important' => array() );
    preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);
    foreach ( $rules as $rule ) {
        $matches = false;
        foreach ( CssValueSplitter::splitTopLevel($rule[1], array( ',' )) as $selector ) {
            $selector = preg_replace('/^:root\s+/', '', trim($selector)) ?? '';
            if ( 1 === preg_match('/^(?:\.[A-Za-z0-9_-]+)+$/', $selector)
                && array() === array_diff(explode('.', ltrim($selector, '.')), $classes) ) {
                $matches = true;
            }
        }
        if ( ! $matches ) {
            continue;
        }
        foreach ( CssRuleAnalyzer::declarationList($rule[2]) as $declaration ) {
            $property = $declaration['name'];
            $value = trim(preg_replace('/\s*!\s*important\s*$/i', '', $declaration['value']) ?? '');
            $tier = 1 === preg_match('/!\s*important\s*$/i', $declaration['value']) ? 'important' : 'normal';
            if ( 'gap' === $property ) {
                $parts = CssValueSplitter::splitTopLevelWhitespace($value);
                $tiers[ $tier ]['row'] = $parts[0];
                $tiers[ $tier ]['column'] = $parts[1] ?? $parts[0];
            } elseif ( 'row-gap' === $property ) {
                $tiers[ $tier ]['row'] = $value;
            } elseif ( 'column-gap' === $property ) {
                $tiers[ $tier ]['column'] = $value;
            }
        }
    }

    return array(
        'row'    => $tiers['important']['row'] ?? $tiers['normal']['row'] ?? 'normal',
        'column' => $tiers['important']['column'] ?? $tiers['normal']['column'] ?? 'normal',
    );
};

$compile = static function (string $html, string $css) use ($groupClasses, $resolvedGaps): array {
    $result = ( new HtmlTransformer() )->transform('<main>' . $html . '</main>', '' === $css ? array() : array( 'static_css' => $css ))->toArray();
    $stylesheets = '';
    foreach ( $result['assets'] as $asset ) {
        if ( 'css' === ( $asset['kind'] ?? '' ) ) {
            $stylesheets .= (string) ( $asset['content'] ?? '' ) . "\n";
        }
    }

    return $resolvedGaps($stylesheets, $groupClasses($result['blocks']));
};

$grid = 'display:grid;grid-template-columns:repeat(3,1fr)';
$flex = 'display:flex;flex-wrap:wrap';
$items = '<p>One</p><p>Two</p><p>Three</p>';

// label => [container declarations, expected [row, column]]
$declarations = array(
    'grid column-gap'          => array( $grid . ';column-gap:24px', array( 'normal', '24px' ) ),
    'grid row-gap'             => array( $grid . ';row-gap:12px', array( '12px', 'normal' ) ),
    'grid row-gap, column-gap' => array( $grid . ';row-gap:12px;column-gap:24px', array( '12px', '24px' ) ),
    'grid gap, column-gap'     => array( $grid . ';gap:8px;column-gap:24px', array( '8px', '24px' ) ),
    'grid column-gap, gap'     => array( $grid . ';column-gap:24px;gap:8px', array( '8px', '8px' ) ),
    'grid gap'                 => array( $grid . ';gap:8px', array( '8px', '8px' ) ),
    'flex column-gap'          => array( $flex . ';column-gap:24px', array( 'normal', '24px' ) ),
    'flex row-gap'             => array( $flex . ';row-gap:12px', array( '12px', 'normal' ) ),
    'flex row-gap, column-gap' => array( $flex . ';row-gap:12px;column-gap:24px', array( '12px', '24px' ) ),
    'flex gap, row-gap'        => array( $flex . ';gap:8px;row-gap:12px', array( '12px', '8px' ) ),
    'flex gap'                 => array( $flex . ';gap:8px', array( '8px', '8px' ) ),
);

foreach ( $declarations as $label => [ $style, $expected ] ) {
    $want = array( 'row' => $expected[0], 'column' => $expected[1] );

    $inline = $compile('<div class="box" style="' . $style . '">' . $items . '</div>', '');
    $assert($want === $inline, 'inline ' . $label, json_encode($inline) ?: '');

    $stylesheet = $compile('<div class="box">' . $items . '</div>', '.box{' . $style . '}');
    $assert($want === $stylesheet, 'stylesheet ' . $label, json_encode($stylesheet) ?: '');
}

// An author rule establishes the layout; the inline style only sets the gap.
$authorLayouts = array(
    'author grid' => array( '<div class="box" style="%s">' . $items . '</div>', '.box{' . $grid . '}' ),
    'author flex' => array( '<ul class="box" style="%s"><li>One</li><li>Two</li></ul>', '.box{display:flex;list-style:none}' ),
);
$inlineGaps = array(
    'column-gap'          => array( 'column-gap:24px', array( 'normal', '24px' ) ),
    'row-gap, column-gap' => array( 'row-gap:12px;column-gap:24px', array( '12px', '24px' ) ),
    'gap'                 => array( 'gap:8px', array( '8px', '8px' ) ),
);
foreach ( $authorLayouts as $layout => [ $html, $css ] ) {
    foreach ( $inlineGaps as $label => [ $style, $expected ] ) {
        $resolved = $compile(sprintf($html, $style), $css);
        $assert(array( 'row' => $expected[0], 'column' => $expected[1] ) === $resolved, $layout . ', inline ' . $label, json_encode($resolved) ?: '');
    }
}

if ( 0 < $failures ) {
    fwrite(STDERR, $failures . ' failure(s), ' . $passes . ' pass(es)' . PHP_EOL);
    exit(1);
}

echo 'inline-gap-longhand-carrier: ' . $passes . ' passed' . PHP_EOL;
