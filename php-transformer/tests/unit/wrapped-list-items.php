<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$fixtures = array(
    'wrapped list items' => '<section><ul class="ticker"><div><li class="ticker-item"><p>Alpha</p></li></div><div><li class="ticker-item"><p>Beta</p></li></div></ul></section>',
    'wrapped inline list items' => '<ul><div><li>Alpha</li></div><div><li>Beta</li></div></ul>',
    'direct list items control' => '<section><ul><li><p>Alpha</p></li><li><p>Beta</p></li></ul></section>',
);
foreach ($fixtures as $name => $html) {
    $result = (new HtmlTransformer())->transform($html)->toArray();
    $output = (string) ($result['serialized_blocks'] ?? '');
    foreach (array('Alpha', 'Beta') as $text) {
        if (!str_contains($output, $text)) throw new RuntimeException("$name dropped $text");
    }
    foreach ($result['fallbacks'] ?? array() as $fallback) {
        if ('li' === ($fallback['tag'] ?? null) && 'unsupported_element' === ($fallback['reason'] ?? null)) throw new RuntimeException("$name reported an unsupported list item");
    }
}

// A wrapper the author sizes is the box the list places: without it every item
// takes its own wider width. An unstyled wrapper still disappears.
$sized = '<style>*{margin:0;padding:0}.row{display:flex}.row>.slot{display:flex;width:26px}.item{width:64px}</style>'
    . '<ul class="row"><div class="slot"><li class="item"><p>Alpha</p></li></div><div class="plain"><li class="item"><p>Beta</p></li></div></ul>';
$output = (string) ((new HtmlTransformer())->transform($sized)->toArray()['serialized_blocks'] ?? '');
if (1 !== preg_match('/<ul class="wp-block-group row[^>]*><!-- wp:group [^>]*--><div class="wp-block-group slot[^>]*><!-- wp:group [^>]*--><li class="wp-block-group item/', $output)) throw new RuntimeException("sized item wrapper was dropped: $output");
if (str_contains($output, 'plain')) throw new RuntimeException("unstyled item wrapper was kept: $output");
fwrite(STDOUT, "wrapped list items regression passed\n");
