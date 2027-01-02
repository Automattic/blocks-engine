<?php
declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$passes = 0;
$failures = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$passes, &$failures): void {
    if ( $condition ) { ++$passes; return; }
    ++$failures;
    fwrite(STDERR, "FAIL: {$message}" . ('' !== $detail ? " - {$detail}" : '') . "\n");
};

// Whole compilation and staged compilation are two drivers of one conversion.
// A page's conversion must depend only on that page and the artifact, never on
// which driver ran it. The inner page links a stylesheet the entry page does
// not; the stylesheet decides whether the menu is a navigation at all.
$menu = '<header class="site-header"><nav class="menu"><a href="/index.html">Home</a><a href="/about.html">About</a><a href="/contact.html">Contact</a></nav></header>';
$page = static fn (string $title, string $links): string => '<!doctype html><html><head><title>' . $title . '</title>' . $links . '</head><body>' . $menu . '<main><h1>' . $title . '</h1><p>' . str_repeat($title . ' body. ', 6) . '</p></main></body></html>';
$artifact = array(
    'entrypoint' => 'index.html',
    'provenance' => array('source_url' => 'https://captured.example/'),
    'files' => array(
        array('path' => 'base.css', 'content' => 'body{margin:0}h1{font-size:2rem}'),
        array('path' => 'inner.css', 'content' => '.menu{display:flex;gap:2rem}.menu a{color:#123456;text-decoration:none;font-weight:700}'),
        array('path' => 'index.html', 'content' => $page('Home', '<link rel="stylesheet" href="base.css">')),
        array('path' => 'about.html', 'content' => $page('About', '<link rel="stylesheet" href="base.css"><link rel="stylesheet" href="inner.css">')),
        array('path' => 'contact.html', 'content' => $page('Contact', '<link rel="stylesheet" href="base.css"><link rel="stylesheet" href="inner.css">')),
    ),
);

$compiler = new ArtifactCompiler();
$whole = $compiler->compile($artifact)->toWordPressSitePlanView()['wordpress_site_plan'] ?? array();
$shared = $compiler->prepareShared($artifact);
$staged = $compiler->compose($shared, $compiler->compilePreparedPages($shared, $compiler->preparePages($artifact, $shared)))->toWordPressSitePlanView()['wordpress_site_plan'] ?? array();

$byPath = static function (array $plan): array {
    $pages = array();
    foreach ( $plan['pages'] ?? array() as $page ) $pages[$page['source_path']] = $page['canonical_block_markup'];
    ksort($pages);
    return $pages;
};
$normalize = static fn (string $markup): string => preg_replace('/blocks-engine-[a-z-]+-[0-9a-f]{12}-\d+/', 'blocks-engine-marker', $markup) ?? $markup;
$wholePages = array_map($normalize, $byPath($whole));
$stagedPages = array_map($normalize, $byPath($staged));

$assert(array_keys($wholePages) === array_keys($stagedPages), 'both drivers plan the same pages', json_encode(array(array_keys($wholePages), array_keys($stagedPages))));
foreach ( $wholePages as $path => $markup ) {
    $assert(
        substr_count($markup, '<!-- wp:navigation ') === substr_count($stagedPages[$path] ?? '', '<!-- wp:navigation '),
        "{$path}: both drivers convert the menu the same way",
        substr_count($markup, '<!-- wp:navigation ') . ' vs ' . substr_count($stagedPages[$path] ?? '', '<!-- wp:navigation ')
    );
}
$origin = static fn (array $plan): ?string => $plan['source']['provenance'][0]['source_url'] ?? null;
$assert('https://captured.example/' === $origin($whole) && $origin($whole) === $origin($staged), 'both drivers keep the artifact source origin', json_encode(array($origin($whole), $origin($staged))));
$slugs = static fn (array $plan): array => array_values(array_map(static fn (array $part): string => (string) $part['slug'], $plan['template_parts'] ?? array()));
$assert($slugs($whole) === $slugs($staged), 'both drivers extract the same template parts', json_encode(array($slugs($whole), $slugs($staged))));
$assert(str_contains($wholePages['about.html'] ?? '', 'color:#123456') || str_contains(implode('', array_column($whole['assets'] ?? array(), 'content')), '#123456'), 'the whole driver applies the stylesheet only the inner pages link');

$hookInput = array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<style>.enhanced .home-copy{display:flex}</style><header class="masthead"><p>Site name</p></header><main><div class="home-copy"><p data-home="yes">Home copy</p></div></main>',
    'about.html' => '<header class="masthead"><p>Site name</p></header><main><p data-about="yes">About copy</p></main>',
), 'script_hooks' => array('index.html' => 'document.querySelector(".masthead"); node.dataset.home; document.body.classList.add("enhanced");', 'about.html' => 'node.dataset.about;'));
$wholeResult = $compiler->compile($hookInput)->toArray();
$shared = $compiler->prepareShared($hookInput);
$receipts = array();
foreach (array_keys($hookInput['files']) as $path) $receipts[] = $compiler->compilePreparedPage($shared, $compiler->preparePage($hookInput, $shared, $path));
$stagedResult = $compiler->compose($shared, $receipts)->toArray();
$wholeHooks = $wholeResult['source_reports']['wordpress_site_plan']['script_hooks'] ?? array();
$stagedHooks = $stagedResult['source_reports']['wordpress_site_plan']['script_hooks'] ?? array();
$assert(2 === count($wholeHooks) && $wholeHooks === $stagedHooks, 'script hook maps agree across both drivers and remain page-local', json_encode(array($wholeHooks, $stagedHooks)));
$assert($byPath($wholeResult['source_reports']['wordpress_site_plan'] ?? array()) === $byPath($stagedResult['source_reports']['wordpress_site_plan'] ?? array()), 'script hook markup agrees across both drivers');

foreach (array($wholeResult, $stagedResult) as $result) {
    $assets = $result['source_reports']['wordpress_site_plan']['assets'] ?? array();
    $assert(str_contains(implode("\n", array_column($assets, 'content')), '.enhanced .home-copy{display:flex}'), 'both drivers publish hook-reachable author CSS');
}

if ( 0 < $failures ) {
    fwrite(STDERR, "staged/whole equivalence FAILED: {$passes} passed, {$failures} failed\n");
    exit(1);
}
echo "staged/whole equivalence passed: {$passes} assertions\n";
