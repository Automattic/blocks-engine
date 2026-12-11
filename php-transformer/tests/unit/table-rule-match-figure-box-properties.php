<?php
declare(strict_types=1);

/**
 * #8380: a captured `table` element rule keeps targeting the inner table when
 * the box-tree sidecar's rule-match table vouches for it.
 *
 * The fixture (tests/fixtures/table-rule-match-capture, reduced from a capture
 * of satiriq.az) styles a collapsed-border table with
 * `table{width:100%;margin:0 auto;border-collapse:collapse;padding-left:10px;…}`.
 * CSS ignores padding on a collapsed-border table, so the source table fills
 * its container. `core/table` carries its class on the `<figure>`, so a
 * compiled `be-m-*` class would move width and padding onto the figure,
 * making it 100% + 20px wide and shifting the table right. The rule keeps its
 * authored selector instead; only its vertical margins move to the figure
 * (#4640).
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$root = dirname(__DIR__) . '/fixtures/table-rule-match-capture/website/';
$files = array(
    array('path' => 'website/index.html', 'kind' => 'html', 'content' => (string) file_get_contents($root . 'index.html')),
    array('path' => 'website/box-tree/index.json', 'kind' => 'json', 'content' => (string) file_get_contents($root . 'box-tree/index.json')),
);
$result = (new ArtifactCompiler())->compile(array('files' => $files, 'entry' => 'website/index.html'))->toArray();
$blocks = (string) ($result['serialized_blocks'] ?? '');
$css = '';
foreach ($result['assets'] ?? array() as $asset) {
    if (str_ends_with((string) ($asset['path'] ?? ''), '.css')) {
        $css .= (string) ($asset['content'] ?? '') . "\n";
    }
}

$fail = static function (string $message) use ($blocks, $css): never {
    fwrite(STDERR, "FAIL: {$message}\n{$blocks}\n{$css}\n");
    exit(1);
};

// The rule match table is honoured: the wrapper's id rule compiles.
if (! str_contains($css, '{overflow-x:auto;background:white}') || ! str_contains($css, '.be-m-')) {
    $fail('the fixture compiles through the rule-match table');
}
if (1 !== preg_match('/<figure class="wp-block-table ([^"]*)"/', $blocks, $figure)) {
    $fail('the table lowers to core/table');
}
if (str_contains($figure[1], 'be-m-')) {
    $fail('the core/table figure must not receive the compiled class of a rule that matched the inner table');
}
if (1 !== preg_match('/(?:^|[}\s])table\{width:100%;border-collapse:collapse;table-layout:fixed;[^{}]*padding-left:10px;padding-right:10px\}/', $css)) {
    $fail('the table-box declarations keep targeting the inner table');
}
if (1 !== preg_match('/:where\(\.(blocks-engine-table-[a-z0-9-]+)\)[^{}]*\{margin-top:0;margin-bottom:0\}/', $css, $marker)
    || ! str_contains($css, '.' . $marker[1] . '>table{margin-block:0!important}')) {
    $fail('the vertical margins still move onto the figure (#4640)');
}
fwrite(STDOUT, "table rule-match figure box properties tests: passed\n");
