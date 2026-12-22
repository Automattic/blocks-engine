<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CapturedCollectionProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$files = require __DIR__ . '/../fixtures/collection-component.php';
$files[0]['content'] = '<html><body><main><section><div><table><thead><tr><th>Item</th></tr></thead><tbody id="rows"></tbody></table></div><div style="display:flex"><button disabled aria-disabled="true" id="more" aria-expanded="false">More</button></div></section></main></body></html>';
$report = json_decode($files[2]['content'], true);
$component = &$report['pages'][0]['components'][0];
$component['selector'] = '#rows';
$component['collection'] = [
    'coverage' => 'complete', 'controls' => ['#more'],
    'members' => [
        ['key' => 'a', 'html' => '<tr><td><strong><a href="/a">Alpha</a></strong></td></tr>'],
        ['key' => 'b', 'html' => '<tr><td><strong><a href="/b">Beta</a></strong></td></tr>'],
    ],
    'states' => [
        ['id' => 'initial', 'members' => ['a']],
        ['id' => 'all-pages', 'members' => ['a']],
        ['id' => 'control-0-0', 'trigger' => ['action' => 'click', 'selector' => '#more'], 'members' => ['a', 'b']],
    ],
];
$files[2]['content'] = json_encode($report);
$result = (new CapturedCollectionProjector())->project($files);
$html = $result['files'][0]['content'];
$blocks = (new HtmlTransformer())->transform($html)->toArray()['serialized_blocks'];
if (!str_contains($blocks, '"categories":[1]') || !str_contains($blocks, '"categories":[0,1]')) {
    throw new RuntimeException('Only Alpha belongs to the initial table. Both rows belong to the expanded table.');
}
if (!str_contains($blocks, 'wp:custom/collection-filter-choice') || !str_contains($blocks, 'aria-expanded="false"')) {
    throw new RuntimeException('The flex row must preserve the expansion button.');
}
if (!str_contains($blocks, 'wp:table ') || !str_contains($blocks, '"mode":"table-expansion"') ||
    substr_count($blocks, '<a href=') !== 2) {
    throw new RuntimeException('Keep a native table the runtime can target with one link per row.');
}
