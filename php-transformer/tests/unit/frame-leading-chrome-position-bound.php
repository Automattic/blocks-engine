<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Leading frame chrome folds into the header part, but a layer selected
// through a child combinator stays a child of its frame: inside the part it
// would have another parent and lose its styling. Only the chrome after it
// folds, so document order is unchanged.
$page = static fn(string $title): string => '<html><head><title>' . $title . '</title>'
    . '<style>.app{min-height:100vh}#root>.frame-stripe{height:12px;background:#567}.search-layer{padding:8px;background:#eee}</style>'
    . '</head><body><div id="root"><div class="frame-stripe"></div><div class="search-layer"><p>Search this site</p></div>'
    . '<div class="app"><header><strong>Atelier</strong><nav><a href="/">Home</a><a href="/about/">About</a></nav></header>'
    . '<main><section><h1>' . $title . '</h1><p>Read about ' . $title . ' and the work we do.</p></section></main>'
    . '<footer><p>Atelier contact details</p></footer></div></div></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $page('Home'),
    'about/index.html' => $page('About'),
    'contact/index.html' => $page('Contact'),
)))->toWordPressSitePlanView()['wordpress_site_plan'];
$fail = static function (string $message): never { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); };
$parts = array_column($plan['template_parts'], 'canonical_block_markup', 'slug');
$header = $parts['header'] ?? $fail('the shared header part should exist');
if (!str_contains($header, 'Search this site') || strpos($header, 'Search this site') > strpos($header, 'Atelier')) $fail('unbound leading chrome should still fold ahead of the header: ' . $header);
if (str_contains($header, 'frame-stripe')) $fail('a child-combinator-bound layer must not move into the header part: ' . $header);
$root = '<div id="root" class="wp-block-group blocks-engine-editor-anchor-root">';
$framed = 0;
foreach (array_column($plan['templates'], 'canonical_block_markup', 'slug') as $slug => $markup) {
    if (!str_contains($markup, '"slug":"header"')) continue;
    ++$framed;
    $opening = strpos($markup, $root);
    if (false === $opening) $fail("{$slug} should keep the #root frame");
    $child = substr($markup, $opening + strlen($root), 160);
    if (!str_starts_with($child, '<!-- wp:template-part {"slug":"frame-decoration"') && !str_starts_with($child, '<!-- wp:group {"className":"frame-stripe')) $fail("{$slug} must keep the stripe as the first child of #root: {$child}");
    if (str_contains($markup, 'Search this site')) $fail("{$slug} should not repeat the folded leading chrome");
}
if ($framed < 2) $fail('multiple templates should render the shared header inside the frame');
echo "frame-leading-chrome-position-bound: passed\n";
