<?php
declare(strict_types=1);

// A clipped screen-reader label before the SVG must not size core's icon, and
// inline-block source items must keep sharing one line.
['candidate' => $blocks, 'css' => $css] = require __DIR__ . '/social-links-screen-only-glyph-fixture.php';

if (1 !== substr_count($blocks, '<!-- wp:social-links ') || 3 !== substr_count($blocks, '<!-- wp:social-link ')) {
    throw new RuntimeException('The labelled icon row becomes one native social-links row with three links.');
}
if (!preg_match_all('/[^{}]*>a>svg\)[^{}]*\{([^}]*)\}/', $css, $glyphRules) || array() === $glyphRules[1]) {
    throw new RuntimeException('Each item projects its source glyph box onto core\'s icon.');
}
foreach ($glyphRules[1] as $declarations) {
    if (str_contains($declarations, '1px') || str_contains($declarations, 'margin:-1px')) {
        throw new RuntimeException('The clipped screen-reader label is not the glyph; its 1px box must not size the icon: ' . $declarations);
    }
    if (!str_contains($declarations, 'width:1em') || !str_contains($declarations, 'height:1em')) {
        throw new RuntimeException('The painted SVG keeps its source size: ' . $declarations);
    }
}
if (!str_contains($blocks, 'blocks-engine-social-source-inline-items')
    || !str_contains($css, 'ul.blocks-engine-social-source-non-list.blocks-engine-social-source-inline-items.wp-block-social-links > li.wp-block-social-link{display:inline-flex}')) {
    throw new RuntimeException('Inline-block source items share one line instead of stacking as blocks.');
}
echo "Social links screen-only glyph passed.\n";
