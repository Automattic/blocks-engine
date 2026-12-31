<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;

$shared = array('.paint{color:red}', '@media(min-width:1px){.paint{color:blue}}');
$long = array();
for ($i = 0; $i < 100; $i++) $long[] = '.shared-' . $i . '{color:red}';
$longer = array();
for ($i = 0; $i < 200; $i++) $longer[] = '.shared-' . $i . '{color:red}';
$many = array_fill(0, 16, array());
foreach ($many as $page => &$rules) for ($i = 0; $i < 10; $i++) {
    // Sixteen copies of these 200 bytes would pay for a file.
    $rules[] = '.state-' . $i . '{content:"' . str_repeat('s', 180) . '"}';
    $rules[] = '.own-' . $page . '-' . $i . '{color:red}';
}
unset($rules);
$cases = array(
    'short runs on many pages' => $many,
    '100 shared rules across 3 pages' => array($long, $long, $long),
    // Shared runs must replay after unique overrides, even when their paths repeat.
    'repeated shared runs around unique runs' => array(
        array_merge($shared, array('.paint{padding:3px}', '.paint{margin:3px}'), $shared),
        array_merge($shared, array('.paint{padding:4px}', '.paint{margin:4px}'), $shared),
    ),
    // Adjacent shared units with different owners must not merge.
    'overlapping owner sets' => array(
        array_merge($shared, $longer, array('.a{color:green}', '.b{color:green}')),
        array_merge($shared, $longer),
        array_merge($shared, array('.c{color:blue}', '.d{color:blue}')),
    ),
    // Runs are page-local, not a global ordering of distinct shared rules.
    'different page order' => array(
        array_merge($shared, $long),
        array_merge($long, $shared),
        array_merge($shared, $long),
    ),
    'unshared pages stay intact' => array(
        array('.a{color:red}', '.b{color:red}'),
        array('.c{color:blue}', '.d{color:blue}'),
    ),
);

// A repeated run earns its own file only by what it saves: short runs stay in
// their page's sheet, so sharing never trades a few bytes for a new request.
$partsPerPage = array(
    'short runs on many pages' => array_fill(0, 16, 1),
    '100 shared rules across 3 pages' => array(1, 1, 1),
    'repeated shared runs around unique runs' => array(1, 1),
    'overlapping owner sets' => array(3, 2, 1),
    'different page order' => array(1, 1, 1),
    'unshared pages stay intact' => array(1, 1),
);

foreach ($cases as $name => $sequences) {
    $files = $expected = array();
    foreach ($sequences as $i => $rules) {
        $page = 0 === $i ? 'index.html' : 'page-' . $i . '.html';
        $files[$page] = '<html><body><main><p>Page ' . $i . '</p></main></body></html>';
        $expected[$page] = $rules;
    }
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
    foreach ($expected as $page => $rules) {
        $result['source_reports']['compiled_site']['assets'][] = array(
            'path' => 'assets/css/editor-static-state-' . $page . '.css',
            'kind' => 'css', 'source' => 'editor-static-state', 'content' => implode('', $rules),
            'stylesheet_placement' => 'after-author', 'stylesheet_target' => 'editor',
            'media' => 'screen', 'compilation' => array('scope' => 'page', 'id' => $page),
        );
    }
    $plan = (new WordPressSitePlan())->fromCompilerResult($result);
    WordPressSitePlan::assertValid($plan);
    $written = array();
    foreach ($plan['writes'] as $write) $written[$write['target_path']] = $write['payload']['data'] ?? '';
    $staticPaths = array();
    foreach ($plan['assets'] as $asset) {
        if ('editor-static-state' === ($asset['source'] ?? null)) $staticPaths[$asset['target_path']] = true;
    }
    $bytes = 0;
    $writtenParts = 0;
    foreach ($staticPaths as $path => $_) {
        $bytes += strlen($written[$path] ?? '');
        if ('' !== ($written[$path] ?? '')) $writtenParts++;
    }
    $before = array_sum(array_map(static fn(array $rules): int => strlen(implode('', $rules)), $expected));
    if ($bytes > $before) throw new RuntimeException($name . ": bytes grew: {$before} -> {$bytes}");
    if ('100 shared rules across 3 pages' === $name && $bytes * 3 !== $before) {
        throw new RuntimeException($name . ": a repeated sheet must be written once: {$before} -> {$bytes}");
    }
    $counts = array();
    foreach ($expected as $page => $rules) {
        $actual = '';
        $count = 0;
        foreach (ThemeBootstrap::documentStylesheets($plan, $page) as $sheet) {
            if (!isset($staticPaths[$sheet['target_path']])) continue;
            if ('screen' !== $sheet['media'] || 'editor' !== $sheet['stylesheet_target']) {
                throw new RuntimeException($name . ': delivery contract changed');
            }
            $actual .= $written[$sheet['target_path']];
            $count++;
        }
        // One sheet drops an earlier copy its identical later rule overrides.
        $effective = array_reverse(array_unique(array_reverse($rules)));
        if (implode('', $effective) !== $actual) throw new RuntimeException($name . ': ordered rule sequence changed for ' . $page);
        $counts[] = $count;
    }
    if ($partsPerPage[$name] !== $counts) {
        throw new RuntimeException($name . ': parts/page ' . implode('/', $counts) . ', expected ' . implode('/', $partsPerPage[$name]));
    }
    echo "{$name}: {$before} -> {$bytes} bytes; {$writtenParts} written parts; parts/page " . implode('/', $counts) . ".\n";
}
