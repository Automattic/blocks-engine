<?php
declare(strict_types=1);

/**
 * An ARIA tab widget whose tab list is a grid of equal columns and whose
 * panels are a responsive grid keeps that layout in core Tabs:
 * - the tab buttons fill their grid cells (core sizes them max-content);
 * - a panel grid that WordPress layout cannot express adds no flow margins
 *   on top of its own `gap`;
 * - the carried button look does not restate what the author's element
 *   rules already give the bare core buttons, nor border paint while no
 *   button draws a border, and states four padding sides as one shorthand.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$transform = static function (string $selectedRule, string $list = 'display:grid', string $phoneList = ''): array {
    $tab = static fn (string $id, string $label, bool $selected): string => '<button type="button" role="tab" aria-selected="' . ( $selected ? 'true' : 'false' ) . '" aria-controls="' . $id . '" class="card' . ( $selected ? ' on' : '' ) . '">' . $label . '</button>';
    $panel = static fn (string $id, string $text, bool $hidden): string => '<div id="' . $id . '" role="tabpanel" class="panel-grid"' . ( $hidden ? ' hidden' : '' ) . '><div><p>' . $text . ' main</p></div><div><p>' . $text . ' aside</p></div></div>';
    $result = ( new HtmlTransformer() )->transform('<!doctype html><html><head><style>'
        . '*{border-width:0;border-style:solid;border-color:#ddd}'
        . 'button,[type=button]{font-family:inherit;color:inherit;margin:0;padding:0;text-transform:none;background-image:none}'
        . '.years{' . $list . ';grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;margin-bottom:24px}' . $phoneList
        . '@media (min-width:640px){.years{grid-template-columns:repeat(4,minmax(0,1fr))}}'
        . '.card{padding-top:12px;padding-bottom:12px;padding-left:16px;padding-right:16px;border-radius:16px;background-color:#f4f4f4;text-align:left}'
        . '.card.on{' . $selectedRule . '}'
        . '.panel-grid{display:grid;grid-template-columns:1fr;gap:24px}'
        . '@media (min-width:1024px){.panel-grid{grid-template-columns:2fr 1fr}}'
        . '</style></head><body><section><div class="years" role="tablist" aria-label="Years">'
        . $tab('p1', 'First', true) . $tab('p2', 'Second', false) . $tab('p3', 'Third', false) . $tab('p4', 'Fourth', false)
        . '</div>' . $panel('p1', 'Alpha', false) . $panel('p2', 'Beta', true) . $panel('p3', 'Gamma', true) . $panel('p4', 'Delta', true)
        . '</section></body></html>')->toArray();
    $serialized = (string) ( $result['serialized_blocks'] ?? '' );
    $css = implode("\n", array_column($result['assets'] ?? array(), 'content'));
    if ( 1 !== preg_match('/<!-- wp:tab-list \{"className":"years (blocks-engine-tab-list-[a-f0-9]+)"/', $serialized, $match) ) {
        return array( $serialized, null, null );
    }
    $scope = preg_quote('.wp-block-tab-list.' . $match[1] . ' button', '/');
    $base = 1 === preg_match('/' . $scope . '\{([^}]*)\}/', $css, $rule) ? explode(';', $rule[1]) : null;
    $active = 1 === preg_match('/' . $scope . '\[aria-selected="true"\]\{([^}]*)\}/', $css, $rule) ? explode(';', $rule[1]) : null;

    return array( $serialized, $base, $active );
};

$failures = array();

// A row on a desktop that is a grid only on phones: the buttons fill their cells there.
[ , $phoneBase ] = $transform('color:#123', 'display:flex', '@media (max-width:600px){.years{display:grid}}');
if ( ! in_array('width:auto', $phoneBase ?? array(), true) ) {
    $failures[] = 'the tab buttons must fill the cells of a phone grid: ' . json_encode($phoneBase);
}

// The selected card only repaints: no button draws a border.
[ $serialized, $base, $active ] = $transform('background-color:#fff;color:#123');
if ( ! preg_match_all('/<!-- wp:tab-panel (\{[^>]*\}) -->/', $serialized, $panels) || 4 !== count($panels[1]) ) {
    $failures[] = 'expected four tab panels';
} else {
    foreach ( $panels[1] as $json ) {
        $attrs = json_decode($json, true);
        if ( ! isset($attrs['layout']) && isset($attrs['style']['spacing']['blockGap']) ) {
            $failures[] = 'a flow-layout tab panel over a source grid must not carry blockGap (core turns it into child margins)';
            break;
        }
    }
}
if ( null === $base || null === $active ) {
    $failures[] = 'tab list must carry a tab trigger class with unselected and selected button rules';
} else {
    if ( ! in_array('width:auto', $base, true) ) {
        $failures[] = 'grid tab buttons must fill their cell (width:auto over core max-content)';
    }
    foreach ( array( 'padding:12px 16px', 'border-radius:16px', 'background-color:#f4f4f4', 'text-align:left', 'border-width:0' ) as $declaration ) {
        if ( ! in_array($declaration, $base, true) ) {
            $failures[] = "unselected button rule lacks {$declaration}";
        }
    }
    foreach ( array( 'font-family:inherit', 'color:inherit', 'margin:0', 'text-transform:none', 'background-image:none', 'border-style:solid', 'border-color:#ddd' ) as $declaration ) {
        if ( in_array($declaration, $base, true) ) {
            $failures[] = "unselected button rule restates {$declaration}";
        }
    }
    foreach ( array( 'background-color:#fff', 'color:#123' ) as $declaration ) {
        if ( ! in_array($declaration, $active, true) ) {
            $failures[] = "selected button rule lacks {$declaration}";
        }
    }
}

// The selected card draws a border, so the border paint stays.
[ , $base, $active ] = $transform('border-width:2px;border-color:#123;background-color:#fff');
if ( null === $base || null === $active ) {
    $failures[] = 'bordered case: missing button rules';
} else {
    if ( ! in_array('border-style:solid', $base, true) ) {
        $failures[] = 'bordered case: the border style must be carried';
    }
    foreach ( array( 'border-width:2px', 'border-color:#123' ) as $declaration ) {
        if ( ! in_array($declaration, $active, true) ) {
            $failures[] = "bordered case: selected button rule lacks {$declaration}";
        }
    }
}

if ( array() !== $failures ) {
    fwrite(STDERR, 'tabs-grid-source-layout FAILED: ' . implode('; ', $failures) . PHP_EOL);
    exit(1);
}
echo "tabs-grid-source-layout: passed\n";
