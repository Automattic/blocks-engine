<?php
declare(strict_types=1);

// A listing query loop renders its cards in the order the source listed them:
// cards dated oldest first query ascending; anything else keeps the newest
// first default.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$failures = array();
foreach (array(
    'oldest first' => array(array('1 October 2026', '24 October 2026', '10 December 2026'), 'asc'),
    'newest first' => array(array('10 December 2026', '24 October 2026', '1 October 2026'), 'desc'),
    'unordered' => array(array('24 October 2026', '1 October 2026', '10 December 2026'), 'desc'),
    'same day' => array(array('1 October 2026', '1 October 2026', '1 October 2026'), 'desc'),
) as $variant => [$dates, $expected]) {
    $files = array('index.html' => '<main><h1>Home</h1><a href="/news/">News</a></main>');
    $cards = '';
    foreach (array('alpha', 'beta', 'gamma') as $index => $slug) {
        $title = ucfirst($slug) . ' news';
        $cards .= '<a class="card" href="/news/' . $slug . '/"><div><time>' . $dates[$index] . '</time><h2>' . $title . '</h2><p>Summary of ' . $slug . '.</p><span>Read more</span></div></a>';
        $files['news/' . $slug . '/index.html'] = '<main><article><time>' . $dates[$index] . '</time><h1>' . $title . '</h1><p>Summary of ' . $slug . '.</p><p>The full ' . $slug . ' story.</p></article></main>';
    }
    $files['news/index.html'] = '<main><h1>News</h1><div class="list">' . $cards . '</div></main>';
    $plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray());
    $markup = array_column($plan['pages'], null, 'source_path')['news/index.html']['canonical_block_markup'];
    $order = preg_match('/<!-- wp:query \{.*?"order":"(asc|desc)","orderBy":"date"/', $markup, $match) ? $match[1] : null;
    if ($expected !== $order) $failures[] = $variant . ': expected ' . $expected . ', got ' . var_export($order, true);
    echo $variant . ': ' . ($expected === $order ? 'ok' : 'FAIL') . "\n";
}
foreach ($failures as $failure) fwrite(STDERR, 'FAIL: ' . $failure . "\n");
exit(array() === $failures ? 0 : 1);
