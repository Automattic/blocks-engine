<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};

// The home page and a captured date archive carry the body class `list-view`,
// the archive alone `month-view`, and no story or page carries either. The
// archive has no page or post of its own, only a record of its root. That
// record must not make its classes count as every route's (issue #10743).
$css = '.copy{color:#123456;padding:13px}.item-view .copy{letter-spacing:1px}.search .copy{margin:3px}.archive .copy{margin:4px}.error404 .copy{margin:5px}.paged .copy{margin:6px}.copy:not(.list-view *){line-height:2}';
for ($i = 0; $i < 220; ++$i) $css .= '.list-view .copy:nth-child(' . ($i + 3) . '){padding:' . $i . 'px;border:1px solid #c9a24d}body.month-view .copy:nth-child(' . ($i + 3) . '){margin:' . $i . 'px;outline:1px solid #c9a24d}';
$files = array('site.css' => $css);
$add = static function (string $path, string $class, string $body, string $head = '') use (&$files): void {
    $files[$path] = '<html><head><title>' . $path . '</title><link rel="stylesheet" href="/site.css">' . $head . '</head><body class="' . $class . '"><main><div class="copy">' . $body . '</div></main></body></html>';
};
$add('index.html', 'list-view', '<h1>Home</h1><p><a href="/2023/04/02/index.html">April</a> <a href="/about/index.html">About</a></p>');
$add('about/index.html', 'item-view', '<h1>About</h1><p>We mill rye.</p>');
foreach (array('01/first', '02/second') as $day) $add('2023/04/' . $day . '/index.html', 'item-view', '<article><h1>Story ' . $day . '</h1><p>Full story.</p></article>', '<meta property="article:published_time" content="2023-04-' . substr($day, 0, 2) . 'T12:00:00Z">');
$add('2023/04/02/index.html', 'archive date list-view month-view', '<h1>April 2, 2023</h1>');
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);
$roots = $plan['theme']['document_roots'] ?? array();
$assert(array('2023/04/02/index.html') === array_column($roots, 'source_path'), 'The date archive is recorded by its root only.');

$written = array();
foreach ($plan['writes'] as $write) if (is_string($write['payload']['data'] ?? null)) $written[$write['target_path']] = $write['payload']['data'];
$loaded = static fn(string $source): string => implode("\n", array_map(static fn(array $sheet): string => 'editor' === $sheet['stylesheet_target'] ? '' : $written[$sheet['target_path']] ?? '', ThemeBootstrap::documentStylesheets($plan, $source)));
$views = array('list-view', 'month-view');
$ruled = static fn(string $css): array => array_values(array_filter($views, static fn(string $class): bool => 1 === preg_match('/(?:^|[\s,{}]|body)\.' . $class . '[^{},]*\{/', $css)));

foreach (array('about/index.html', '2023/04/01/first/index.html', '2023/04/02/second/index.html') as $source) {
    $sheet = $loaded($source);
    $assert(array() === $ruled($sheet), $source . ' loads no rule for a body class only the home page and the archive have: ' . implode(' ', $ruled($sheet)));
    foreach (array('.item-view', '.search', '.archive', '.error404', '.paged') as $kept) $assert(str_contains($sheet, $kept), $source . ' keeps the rules for ' . $kept . ', which it or WordPress carries.');
    $assert(str_contains($sheet, ':not(.list-view *)'), $source . ' keeps a rule that excludes the class.');
}
$assert(array('list-view') === $ruled($loaded('index.html')), 'The home page keeps the rules for its own body class only.');
$assert($views === $ruled($loaded('2023/04/02/index.html')), 'The archive keeps the rules for its body classes.');
// Search, the 404 page, further archives and pages made later load the fallback.
$fallback = '';
foreach (ThemeBootstrap::stylesheetDelivery($plan['assets'], $plan['pages'], $roots)['enqueues'] as $enqueue) if ($enqueue['fallback']) $fallback .= $written[$enqueue['target_path']] . "\n";
$assert($views === $ruled($fallback), 'A view no captured document owns keeps every rule.');
foreach ($plan['assets'] as $asset) if (is_string($asset['stylesheet_deliveries'][''] ?? null)) $assert($views === $ruled($written[$asset['stylesheet_deliveries']['']]), 'So does the lighter copy for such views.');
echo "Archive root class stylesheet delivery passed\n";
