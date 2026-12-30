<?php
declare(strict_types=1);

/**
 * Tab panels grouped in their own box beside the tablist convert to core/tabs:
 * the box becomes core/tab-panels, and a panel its source hides by class shows
 * once it is selected. A tab row that is flex at some width keeps its wrapping.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$css = '.pane{display:none}.pane.is-active{display:block}@media(min-width:900px){.pane.is-active{display:grid}}'
    . '.switcher-menu{display:grid}@media(max-width:700px){.switcher-menu{display:flex;overflow:scroll}}';
$page = static fn (string $extra = '', string $inBox = ''): string => '<!doctype html><html><head><style>' . $css . '</style></head><body><div class="switcher">'
    . '<div class="switcher-menu" role="tablist"><a class="trigger" role="tab" href="#p0" aria-controls="p0" aria-selected="true"><div>Press</div></a>'
    . '<a class="trigger" role="tab" href="#p1" aria-controls="p1" aria-selected="false"><div class="tone">Interviews</div></a></div>' . $extra
    . '<div class="switcher-content"><div class="pane is-active" id="p0" role="tabpanel"><p>First body</p></div>' . $inBox
    . '<div class="pane" id="p1" role="tabpanel"><p>Second body</p></div></div></div></body></html>';
$transform = static fn (string $html): array => ( new HtmlTransformer() )->transform($html)->toArray();

$failures = array();
$result = $transform($page());
$markup = (string) $result['serialized_blocks'];
$styles = implode("\n", array_column($result['assets'] ?? array(), 'content'));
if ( ! preg_match('/<!-- wp:tabs .*<!-- wp:tab-panels \{"className":"switcher-content"\}.*First body.*Second body/s', $markup) ) {
    $failures[] = 'the box of panels should become core/tab-panels: ' . $markup;
}
if ( ! str_contains($markup, 'role="tab">Press</button>') || ! str_contains($markup, '<span class="tone">Interviews</span></button>') ) {
    $failures[] = 'labels should hold phrasing content only';
}
if ( ! preg_match('/"className":"pane [^"]*(blocks-engine-tab-panel-[0-9a-f]+)"/', $markup, $match) ) {
    $failures[] = 'the panel hidden by class should carry the shown display';
} else {
    $selector = '.wp-block-tab-panel.' . $match[1] . ':not([hidden])';
    if ( ! str_contains($styles, $selector . '{display:block}') || ! preg_match('/@media[^{]*900px[^{]*\{\s*' . preg_quote($selector, '/') . '\{display:grid\}\s*\}/', $styles) ) {
        $failures[] = 'the shown display should hold at every width: ' . $styles;
    }
}
if ( ! preg_match('/\.wp-block-tab-list\.blocks-engine-tab-list-[0-9a-f]+\{[^}]*flex-wrap:nowrap/', $styles) ) {
    $failures[] = 'a tab row that scrolls sideways should stay one row: ' . $styles;
}
$kept = (string) $transform($page('', '<p>Between</p>'))['serialized_blocks'];
if ( str_contains($kept, '<!-- wp:tabs') || ! str_contains($kept, 'Between') ) {
    $failures[] = 'content among the panels must be kept';
}
$nested = (string) $transform(str_replace(array( '<div class="switcher-content">', '</div></div></body>' ), array( '<div class="outer"><div class="switcher-content">', '</div></div></div></body>' ), $page()))['serialized_blocks'];
if ( ! preg_match('/<!-- wp:tabs .*<!-- wp:tab-panels \{"className":"outer switcher-content"\}.*First body.*Second body/s', $nested) ) {
    $failures[] = 'a second box around the panels should join the first in core/tab-panels: ' . $nested;
}

if ( array() !== $failures ) {
    fwrite(STDERR, 'tabs-panels-in-own-box FAILED: ' . implode('; ', $failures) . PHP_EOL);
    exit(1);
}
echo "tabs-panels-in-own-box: passed\n";
