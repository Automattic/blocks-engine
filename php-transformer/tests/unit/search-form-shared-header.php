<?php
declare(strict_types=1);

// The class naming a header's search form comes from its place in the header.
// On a site with two headers, one page without the banner that stands before
// the header elsewhere must not leave a header in the content of other pages.

require dirname(__DIR__, 2) . '/vendor/autoload.php';
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$failed = 0;
$assert = static function (bool $condition, string $message, mixed $context = null) use (&$failed): void { if (!$condition) { ++$failed; fwrite(STDERR, "FAIL: {$message}\n" . (null === $context ? '' : json_encode($context, JSON_UNESCAPED_SLASHES) . "\n")); } };

$form = '<form class="find" action="/search"><div class="field"><input type="search" name="q" placeholder="Search the journal"></div><input type="submit" value="Go"></form>';
$page = static fn(string $slug, string $banner, string $css = '', string $search = ''): array => array('path' => $slug . '.html', 'content' => '<!doctype html><html><head><title>' . $slug . '</title><style>' . $css . '#masthead{padding:8px}.find{display:flex}.find .field{padding:4px}.find input{color:#234}</style></head><body><div class="page">' . $banner . '<div class="centered"><header id="masthead"><p>Field Journal</p>' . ('' === $search ? $form : $search) . '</header><main><h1>' . $slug . '</h1><p>Notes about ' . $slug . '.</p></main><footer><p>Written outdoors.</p></footer></div></div></body></html>');
$compile = static fn(array $files): array => (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];

$banner = '<div class="photo"></div>';
$other = '<p>Archive</p>' . $form;
$plan = $compile(array($page('index', $banner), $page('meadow', $banner), $page('orchard', $banner), $page('lake', $banner, '', $other), $page('hill', $banner, '', $other), $page('river', '', 'h1{color:#345}')));
$headers = array();
foreach ($plan['template_parts'] as $part) if ('header' === $part['area']) $headers[$part['slug']] = $part['placement']['source_paths'];
$assert(2 === count($headers), 'the site has two headers', $headers);
$assert(!str_contains(implode('', array_column($plan['pages'], 'canonical_block_markup')), '<!-- wp:search'), 'no page keeps its header in its content', array_column($plan['pages'], 'source_path'));
$assert(in_array('river.html', $headers['header'] ?? array(), true), 'the page without a banner uses the shared header', $headers);

$plan = $compile(array($page('index', '', '', '<div>' . $form . '</div><div>' . $form . '</div>')));
preg_match_all('/<!-- wp:search \{.*?"className":"([^"]*)"/', implode('', array_column(array_merge($plan['template_parts'], $plan['pages']), 'canonical_block_markup')), $searches);
$assert(2 === count(array_unique($searches[1])), 'two searches in one header keep separate classes', $searches[1]);

if ($failed) exit(1);
echo "search-form-shared-header: OK\n";
