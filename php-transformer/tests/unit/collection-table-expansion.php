<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CapturedCollectionProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$files = require __DIR__ . '/../fixtures/collection-component.php';
$files[0]['content'] = '<html><body><main><section><div><table><thead><tr><th>Item</th></tr></thead><tbody id="rows"></tbody></table></div><div style="display:flex"><button class="btn" aria-controls="rows" disabled aria-disabled="true" id="more" aria-expanded="false"><span class="icon-16"><svg aria-hidden="true" viewBox="0 0 12 12"><path d="M0 0L6 6L12 0"/></svg></span>More</button></div></section></main></body></html>';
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
$compile = static function (array $report) use ($files): array {
    $files[2]['content'] = json_encode($report, JSON_THROW_ON_ERROR);
    $result = (new CapturedCollectionProjector())->project($files);
    return (new HtmlTransformer())->transform($result['files'][0]['content'])->toArray();
};
$native = $compile($report);
$blocks = $native['serialized_blocks'];
$component['collection']['states'][0]['members'] = ['b'];
if (str_contains($compile($report)['serialized_blocks'], '"mode":"table-expansion"')) {
    throw new RuntimeException('A non-prefix selection is not a row expansion.');
}
$component['collection']['states'][0]['members'] = ['a'];
$component['collection']['members'][1]['html'] = '<tr><td><video src="clip.mp4"></video></td></tr>';
$preserved = $compile($report)['serialized_blocks'];
if (!str_contains($preserved, 'wp:html ') && !str_contains($preserved, 'wp:html -->')) {
    throw new RuntimeException('The media table should exercise preserved markup.');
}
if (in_array('--browser', $argv, true)) {
    $filter = $native['source_reports']['generated_blocks'][0];
    echo json_encode([
        'native' => $blocks,
        'preserved' => $preserved,
        'view' => $filter['view_js'],
        'css' => $filter['assets']['style.css'],
    ], JSON_THROW_ON_ERROR);
    return;
}
if (!str_contains($blocks, '"categories":[1]') || !str_contains($blocks, '"categories":[0,1]')) {
    throw new RuntimeException('Only Alpha belongs to the initial table. Both rows belong to the expanded table.');
}
if (!str_contains($blocks, 'wp:custom/collection-filter-choice') || !str_contains($blocks, 'aria-expanded="false"')) {
    throw new RuntimeException('The flex row must preserve the expansion button.');
}
if (!str_contains($blocks, 'wp:table ') || !str_contains($blocks, '"mode":"table-expansion"') ||
    substr_count($blocks, '<a href="/a">Alpha</a>') !== 1 || substr_count($blocks, '<a href="/b">Beta</a>') !== 1) {
    throw new RuntimeException('Keep a native table the runtime can target with one link per row.');
}
if (!preg_match('/<button [^>]*class="btn"[^>]*aria-controls="rows"[^>]*><span class="icon-16"><svg\b.*?<\/svg><\/span>More<\/button>/', $blocks)) {
    throw new RuntimeException('Preserve the styled control, its target and its leading icon.');
}
