<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;

$branch = '<div id="bread-case" class="display-case"><div id="bread-shelf" class="display-shelf">'
    . '<h2>Seeded rolls</h2><p>Baked this morning</p></div></div>';
for ($i = 0; $i < 16; ++$i) {
    $branch = '<div id="rack-' . $i . '"><p>Fresh bread</p>' . $branch . '</div>';
}
$compile = static function (string $body): array {
    $html = '<!doctype html><html><head><style>.shop-floor{display:flex;flex-direction:column}'
        . '.display-case > .display-shelf{display:grid}</style></head><body>' . $body . '</body></html>';
    return (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
};

$framed = $compile('<main id="sales-floor" class="shop-floor"><section id="bread"><h1>Our bread</h1>' . $branch
    . '</section><section id="hours"><h2>Hours</h2><p>Open every day</p></section></main>');
$markup = $framed['source_reports']['wordpress_site_plan']['pages'][0]['canonical_block_markup'];
if (!str_contains($framed['serialized_blocks'], '/layout-shell ') || str_contains($markup, 'id="sales-floor"')) {
    throw new RuntimeException('The fixture must first fold the chain and then move its main into the template.');
}
if (str_contains($markup, '/layout-shell ')) {
    throw new RuntimeException('The chain must be native once the saved page has room for both Groups.');
}
$anchors = array();
$index = new BlockMarkupIndex($markup);
foreach ($index->tokens() as $token) {
    if ($token['closing'] || 'group' !== $token['name']) continue;
    $attrs = json_decode($token['attributes'], true);
    if (isset($attrs['anchor'])) $anchors[$attrs['anchor']] = array($token['offset'], $attrs['className'] ?? '');
}
$ranges = array_column($index->ranges(), null, 'offset');
[$outer, $outerClasses] = $anchors['bread-case'] ?? array(null, '');
[$inner, $innerClasses] = $anchors['bread-shelf'] ?? array(null, '');
if (null === $outer || null === $inner || $index->parent($ranges[$inner]) !== $ranges[$outer]
    || !str_contains($outerClasses, 'display-case') || !str_contains($innerClasses, 'display-shelf')) {
    throw new RuntimeException('Restoration must preserve both editable source identities and their parent-child edge.');
}
$box = static function (string $markup): string {
    $document = new DOMDocument();
    @$document->loadHTML($markup);
    $element = $document->getElementById('bread-case');
    if (null === $element) throw new RuntimeException('The source box must still exist.');
    return (string) preg_replace('/<!--.*?-->/s', '', $document->saveHTML($element));
};
if ($box($framed['serialized_blocks']) !== $box($markup)) {
    throw new RuntimeException('Restoration must leave the wrapper HTML and its contents unchanged.');
}

$unframed = $compile('<div id="outer"><p>Bakery counter</p><div id="inner"><p>Today</p>' . $branch . '</div></div>');
if (!str_contains($unframed['source_reports']['wordpress_site_plan']['pages'][0]['canonical_block_markup'], '/layout-shell ')) {
    throw new RuntimeException('A chain that still exceeds the saved depth budget must stay folded.');
}
echo "Depth-folded groups after frame extraction passed\n";
