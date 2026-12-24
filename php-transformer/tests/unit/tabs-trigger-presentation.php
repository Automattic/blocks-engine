<?php
declare(strict_types=1);

/**
 * An ARIA tab widget imported as core/tabs keeps its source tab button look.
 * core/tab-list saves bare buttons, so the source classes match nothing; the
 * tab list carries a class whose rules restate the unselected look on every
 * button and the selected differences on the selected one. The unselected text
 * colour is the tab list's own, which core saves on every button, so the
 * block's colour control edits it.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$source = '<!doctype html><html><head><style>'
    . '.pill{padding:12px 20px;border-radius:12px;font-weight:600;background:#e6f2ec;color:#14532d;border:0}'
    . '.pill.on{background:#14532d;color:#fff}'
    . '</style></head><body><section><div class="pills" role="tablist" aria-label="Choices">'
    . '<button type="button" role="tab" aria-selected="true" aria-controls="a" class="pill on">First</button>'
    . '<button type="button" role="tab" aria-selected="false" aria-controls="b" class="pill">Second</button></div>'
    . '<div id="a" role="tabpanel"><p>Alpha text</p></div><div id="b" role="tabpanel" hidden><p>Beta text</p></div>'
    . '</section></body></html>';
$result = ( new HtmlTransformer() )->transform($source)->toArray();
$serialized = (string) ( $result['serialized_blocks'] ?? '' );
$css = implode("\n", array_column($result['assets'] ?? array(), 'content'));

$failures = array();
if ( 1 !== preg_match('/<!-- wp:tab-list \{"className":"pills (blocks-engine-tab-list-[a-f0-9]+)"/', $serialized, $match) ) {
    $failures[] = 'tab list must carry a tab trigger class';
} else {
    $scope = '.wp-block-tab-list.' . $match[1];
    if ( 1 !== preg_match('/' . preg_quote($scope . ' button{', '/') . '([^}]*)\}/', $css, $base) ) {
        $failures[] = 'missing the unselected button rule';
    } else {
        foreach ( array( 'padding:12px 20px', 'border-radius:12px', 'background:#e6f2ec' ) as $declaration ) {
            if ( ! str_contains($base[1], $declaration) ) {
                $failures[] = "unselected button rule lacks {$declaration}";
            }
        }
    }
    if ( 1 !== preg_match('/' . preg_quote($scope . ' button[aria-selected="true"]{', '/') . '([^}]*)\}/', $css, $active) ) {
        $failures[] = 'missing the selected button rule';
    } elseif ( ! str_contains($active[1], 'background:#14532d') || ! str_contains($active[1], ';color:#fff !important') ) {
        $failures[] = 'selected button rule must carry the selected background and color';
    }
    if ( 1 === preg_match('/(?:^|;)color:/', $base[1] ?? '') ) {
        $failures[] = 'the unselected color belongs to the block, not to a rule';
    }
    if ( ! str_contains($serialized, '"style":{"color":{"text":"#14532d"}}')
        || 2 !== substr_count($serialized, '<button class="has-text-color" style="color:#14532d" type="button" role="tab">') ) {
        $failures[] = 'the tab list must save its text color on every button';
    }
    if ( ! str_contains($css, $scope . ' button[aria-selected="true"]::before{display:none}') ) {
        $failures[] = 'core underline must be hidden for a source tab that draws none';
    }
}

// A palette colour reaches the block and each of its buttons.
$plan = ( new ArtifactCompiler() )->compile(array(
    'entrypoint' => 'index.html',
    'files' => array( 'index.html' => str_replace('<section>', '<section><h2 style="color:#14532d">Plans</h2><p style="color:#14532d">Pick one</p>', $source) ),
))->toArray()['source_reports']['wordpress_site_plan'] ?? array();
$page = (string) ( $plan['pages'][0]['canonical_block_markup'] ?? '' );
if ( 1 !== preg_match('/<!-- wp:tab-list \{.*?"color":\{"text":"var:preset\|color\|([a-z0-9-]+)"\}/', $page, $preset)
    || 2 !== substr_count($page, '<button class="has-text-color" style="color:var(--wp--preset--color--' . $preset[1] . ')" type="button" role="tab">') ) {
    $failures[] = 'the tab list text color must follow the palette on every button';
}

if ( array() !== $failures ) {
    fwrite(STDERR, 'tabs-trigger-presentation FAILED: ' . implode('; ', $failures) . PHP_EOL);
    exit(1);
}
echo "tabs-trigger-presentation: passed\n";
