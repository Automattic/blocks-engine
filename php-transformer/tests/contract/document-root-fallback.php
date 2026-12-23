<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DocumentRootContext;

function apply_filters(string $hook, mixed $value): mixed { return $value; }
function is_singular(): bool { return $GLOBALS['captured_request']; }
function get_queried_object_id(): int { return 1; }
function get_post_type(int $id): string { return $GLOBALS['requested_post_type'] ?? 'post'; }
function get_page_uri(int $id): string { return 'new-page'; }
function get_post_meta(int $id, string $key, bool $single): string { return $GLOBALS['captured_identity']; }
function get_page_template_slug(int $id): string { return ''; }
function get_option(string $name): int { return 0; }
function is_front_page(): bool { return false; }
function is_category(): bool { return false; }
function is_tag(): bool { return false; }
function is_tax(): bool { return false; }
function is_author(): bool { return false; }
function is_date(): bool { return $GLOBALS['date_request'] ?? false; }
function get_query_var(string $key): int { return 'year' === $key ? 2026 : ('monthnum' === $key ? 12 : 0); }
function get_month_link(int $year, int $month): string { return "$year/$month/"; }
function wp_make_link_relative(string $url): string { return $url; }

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$document = static fn(int $id): string => '<!doctype html><html class="shared-root root-' . $id . '" data-site="same" data-route="' . $id . '"><head><title>Page ' . $id . '</title></head><body class="breakdance page-id-' . $id . '" data-site="same" data-route="' . $id . '"' . (1 === $id ? ' data-only="first"' : '') . '><main><h1>Page ' . $id . '</h1></main></body></html>';
$compile = static fn(array $files): array => (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$bootstrap = static fn(array $plan): string => array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data'];
$plan = $compile(array('index.html' => $document(1), 'about.html' => $document(2)));

// Execute the registry and resolver from the emitted functions.php, without
// unrelated WordPress hooks or a database. No intersection runs in this code.
$resolve = static function (string $bootstrap): Closure {
    unset($GLOBALS['blocks_engine_document_roots'], $GLOBALS['blocks_engine_document_attributes'], $GLOBALS['blocks_engine_document_fallback']);
    $start = strpos($bootstrap, 'global $blocks_engine_document_roots');
    $end = strpos($bootstrap, "add_filter( 'language_attributes'", $start);
    if (false === $start || false === $end) throw new RuntimeException('Missing emitted document resolver.');
    eval(substr($bootstrap, $start, $end - $start) . "\n}");
    return $GLOBALS['blocks_engine_document_attributes'];
};
$attributes = $resolve($bootstrap($plan));
$GLOBALS['captured_request'] = false;
foreach (array('404', 'search', 'archive') as $request) {
    $assert(array('data-site' => 'same', 'class' => 'breakdance') === $attributes('body'), $request . ' retains only shared body attributes.');
    $html = $attributes('html');
    $assert('same' === ($html['data-site'] ?? null) && !isset($html['data-route']), $request . ' retains only identical non-class html attributes.');
    $assert(in_array('shared-root', explode(' ', $html['class'] ?? ''), true) && !preg_match('/root-[12]|be-r-/', $html['class'] ?? ''), $request . ' excludes per-document html classes.');
}
$GLOBALS['captured_request'] = true;
$GLOBALS['captured_identity'] = $plan['pages'][0]['reconciliation_identity'];
$assert(str_contains($attributes('body')['class'], 'page-id-1'), 'Captured routes still resolve their full attributes.');
$GLOBALS['captured_request'] = false;
$pages = $plan['pages'];
$pages[1]['document_metadata']['body_attributes'] = array();
$attributes = $resolve(DocumentRootContext::bootstrap($pages));
$assert(array() === $attributes('body'), 'A root with no attributes prevents inheritance from another root.');
$pages[1]['synthetic'] = true;
$attributes = $resolve(DocumentRootContext::bootstrap($pages));
$assert(str_contains($attributes('body')['class'] ?? '', 'breakdance'), 'Synthetic pages do not participate in captured-root unanimity.');
$file = static fn(string $path, string $type, string $view, int $id): array => array(
    'path' => $path,
    'metadata' => array('post_type' => $type),
    'content' => '<html data-view="' . $view . '"><head><title>Entry ' . $id . '</title></head><body class="theme ' . $view . ' entry-' . $id . '" data-entry="' . $id . '"><main><h1>Entry ' . $id . '</h1></main></body></html>',
);
$files = array($file('index.html', 'page', 'home-view', 1), $file('about.html', 'page', 'page-view', 2), $file('2026/12/index.html', 'page', 'archive date', 3), $file('one.html', 'post', 'item-view', 4), $file('two.html', 'post', 'item-view', 5));
$plan = $compile($files);
$attributes = $resolve($bootstrap($plan));
$GLOBALS['captured_request'] = true;
$GLOBALS['captured_identity'] = '';
$assert(array('class' => 'theme item-view') === $attributes('body'), 'A new post inherits only the body state shared by captured posts.');
$assert('item-view' === ($attributes('html')['data-view'] ?? null), 'A new post also inherits unanimous HTML attributes from captured posts.');
$GLOBALS['captured_identity'] = array_column($plan['pages'], 'reconciliation_identity', 'source_path')['one.html'];
$assert('4' === ($attributes('body')['data-entry'] ?? null), 'A captured post still resolves its full root state.');
$GLOBALS['captured_identity'] = '';
$GLOBALS['requested_post_type'] = 'page';
$assert('theme page-view entry-2' === ($attributes('body')['class'] ?? null), 'A new page inherits page state, not front-page state.');
$GLOBALS['requested_post_type'] = 'post';
$attributes = $resolve($bootstrap($compile(array_slice($files, 0, 3))));
$assert('page-view' === ($attributes('html')['data-view'] ?? null), 'With no captured posts, a new post inherits captured singular state.');
$GLOBALS['captured_request'] = false;
$assert(array('class' => 'theme') === $attributes('body'), 'An uncaptured non-singular request still uses site-wide state.');
$GLOBALS['date_request'] = true;
$assert('3' === ($attributes('body')['data-entry'] ?? null), 'A captured archive still resolves its full root state.');
fwrite(STDOUT, "Document root fallback contracts passed\n");
