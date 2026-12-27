<?php
declare(strict_types=1);

/**
 * A source menu whose cascade stacks its links in a column keeps that stack on
 * core/navigation: the emitted block carries the vertical flex orientation and
 * the source cross-axis alignment as justifyContent, and a print-scoped rule
 * hiding nav chrome never downgrades the resolved display to a flow layout.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$passes = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures, &$passes): void {
    if ( $condition ) {
        ++$passes;
        return;
    }

    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ( '' === $detail ? '' : ' - ' . $detail ) . PHP_EOL);
};
$transform = static function (string $html): array {
    return ( new HtmlTransformer() )->transform($html)->toArray();
};
$navigation = static function (array $result): ?array {
    foreach ( $result['blocks'] ?? array() as $block ) {
        if ( is_array($block) && 'core/navigation' === ($block['blockName'] ?? '') ) {
            return $block;
        }
    }

    return null;
};

$links = '';
foreach ( array( 'Home', 'About', 'Podcasts', 'Blog', 'Contact', 'Speaking' ) as $label ) {
    $links .= '<a href="/' . strtolower($label) . '/">' . $label . '</a>';
}

// The reported shape: a class-authored `flex flex-col` menu. Without the
// orientation the generated container renders core's row default.
$utilities = '.flex{display:flex}.flex-col{flex-direction:column}.gap-3{gap:0.75rem}'
    . '.items-center{align-items:center}.items-end{align-items:flex-end}';
$columnResult = $transform('<style>' . $utilities . '</style><nav class="flex flex-col gap-3">' . $links . '</nav>');
$column = $navigation($columnResult);
$layout = is_array($column['attrs']['layout'] ?? null) ? $column['attrs']['layout'] : array();
$assert(
    array( 'type' => 'flex', 'orientation' => 'vertical', 'justifyContent' => 'left' ) === $layout,
    'a class-authored flex-column navigation emits the vertical orientation with left justification',
    json_encode($layout)
);
$assert(
    str_contains((string) ($columnResult['serialized_blocks'] ?? ''), '"layout":{"type":"flex","orientation":"vertical","justifyContent":"left"}'),
    'the vertical orientation survives canonical navigation serialization',
    substr((string) ($columnResult['serialized_blocks'] ?? ''), 0, 300)
);

// The source cross-axis alignment is the justification core reads horizontally.
$endColumn = $navigation($transform('<style>' . $utilities . '</style><nav class="flex flex-col items-end">' . $links . '</nav>'));
$assert(
    'right' === ($endColumn['attrs']['layout']['justifyContent'] ?? null),
    'a right-aligned source column justifies right'
);
$centerColumn = $navigation($transform('<style>' . $utilities . '</style><nav class="flex flex-col items-center">' . $links . '</nav>'));
$assert(
    'center' === ($centerColumn['attrs']['layout']['justifyContent'] ?? null),
    'a center-aligned source column justifies center'
);

// A horizontal menu stays core's row: no vertical orientation. A row that
// never wraps carries only core's native flexWrap:nowrap (#2987).
$row = $navigation($transform('<style>' . $utilities . '</style><nav class="flex items-center">' . $links . '</nav>'));
$assert(
    ! isset($row['attrs']['layout']) || array( 'type' => 'flex', 'flexWrap' => 'nowrap' ) === $row['attrs']['layout'],
    'a horizontal navigation keeps the core row default untouched',
    json_encode($row['attrs']['layout'] ?? null)
);

// Print chrome is conditional presentation of another medium: `@media print`
// hiding nav elements must not downgrade the column's resolved display to a
// non-flex value (which would emit core's flow layout over the stack).
$printHidden = $navigation($transform(
    '<style>' . $utilities . '@media print{nav,footer,button{display:none !important}}</style>'
    . '<nav class="flex flex-col gap-3">' . $links . '</nav>'
));
$assert(
    array( 'type' => 'flex', 'orientation' => 'vertical', 'justifyContent' => 'left' ) === ($printHidden['attrs']['layout'] ?? null),
    'a print-scoped display rule does not turn the column into a flow layout',
    json_encode($printHidden['attrs']['layout'] ?? null)
);

$markedLinks = '<a class="entry" href="/" aria-current="page"><span class="dot on" aria-hidden="true"></span>Overview</a>'
    . '<a class="entry dim" href="/other">Other<span class="dot off" aria-hidden="true"></span></a>'
    . '<a class="entry dim" href="/third">Third</a>';
$cases = array(
    'hidden until desktop' => array(
        'body{color:#eee}a{color:inherit}.menu{display:none;flex-direction:column}'
            . '@media(min-width:1024px){.menu{display:flex}}'
            . '.entry{display:flex;gap:12px}.dim{color:#888}.dot{width:6px;height:6px}.on{background:#eee}.off{border:1px solid transparent}',
        $markedLinks, 'left',
        array('min-width:1024px', 'display:none', 'width:6px;height:6px', 'background:#eee', 'border:1px solid transparent', '[aria-current="page"]{color:#eee}', 'color:#888'),
    ),
    'tablet column between rows' => array(
        '.menu{display:flex;justify-content:space-between}'
            . '@media(min-width:600px) and (max-width:900px){.menu{flex-direction:column;align-items:flex-end}}',
        $links, 'right', array('flex-direction:row!important', 'flex-direction:column!important', 'align-items:flex-end!important', 'justify-content:space-between!important'),
    ),
    'current utility without a resting capture' => array(
        '.menu{display:flex;flex-direction:column}.lit{color:#eee}.dim{color:#888}',
        '<a class="lit" href="/" aria-current="page">Overview</a><a class="dim" href="/other">Other</a><a class="dim" href="/third">Third</a>',
        'left', array('[aria-current="page"]{color:#eee}', 'color:#888'),
    ),
    'unchanged horizontal output' => array('.menu{display:flex}', '<a href=/a>A</a><a href=/b>B</a>', null, array()),
);
foreach ( $cases as $case => [$css, $items, $justify, $rules] ) {
    $result = $transform('<style>' . $css . '</style><nav class="menu">' . $items . '</nav>');
    $nav = $navigation($result);
    if ( null === $justify ) {
        $assert('858b626f3e1008b82647fb02e153ac912761917d0ab52d4ad1d15fec8090b086' === hash('sha256', serialize(array($result['serialized_blocks'], $result['assets']))), $case);
        continue;
    }
    $layout = $nav['attrs']['layout'] ?? array();
    $assert('vertical' === ($layout['orientation'] ?? null) && $justify === ($layout['justifyContent'] ?? null), $case . ': native layout');
    $projected = implode("\n", array_column($result['assets'], 'content'));
    foreach ( $rules as $rule ) {
        $assert(str_contains($projected, $rule), $case . ': projects ' . $rule);
    }
    if ( $items === $markedLinks ) {
        foreach ( array('Overview', 'Other') as $index => $label ) {
            $link = $nav['innerBlocks'][$index] ?? array();
            $decoration = $link['attrs']['metadata']['blocksEngineNavigationAnchor']['decorations'][0] ?? array();
            $assert('core/navigation-link' === ($link['blockName'] ?? null) && $label === ($link['attrs']['label'] ?? null), $case . ': ' . $label . ' stays editable');
            $assert('span' === ($decoration['tag'] ?? null) && (bool) $index === ($decoration['after'] ?? null), $case . ': ' . $label . ' keeps its decoration position');
            preg_match('/blocks-engine-navigation-artwork-[\\w-]+/', $decoration['className'] ?? '', $marker);
            $assert(isset($marker[0]) && str_contains($projected, '.' . $marker[0]), $case . ': ' . $label . ' decoration has a CSS subject');
        }
    }
}

if ( 0 < $failures ) {
    fwrite(STDERR, "Navigation vertical orientation contract: {$failures} failed, {$passes} passed\n");
    exit(1);
}

echo "Navigation vertical orientation contract passed: {$passes} assertions\n";
