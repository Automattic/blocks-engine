<?php
declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;

$request = array();
function apply_filters(string $hook, mixed $value): mixed { return $value; }
function is_singular(?string $type = null): bool { return null === $type ? true : $type === $GLOBALS['request']['type']; }
function get_queried_object_id(): int { return 7; }
function get_post_meta(int $id, string $key, bool $single): string { return $GLOBALS['request']['identity']; }
function get_post_type(int $id): string { return $GLOBALS['request']['type']; }
function get_page_uri(int $id): string { return $GLOBALS['request']['uri']; }
function get_page_template_slug(int $id): string { return $GLOBALS['request']['template']; }
function is_front_page(): bool { return false; }
function get_theme_file_uri(string $path): string { return $path; }
function wp_enqueue_style(string $handle): void { $GLOBALS['enqueued'][] = $handle; }

$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };

// Three posts share one route template but captured different route CSS, so
// that template cannot replay one sequence. One of them also lends its CSS to
// the authored `single` template. Its own CSS must still load on the post
// itself, which keeps the shared template, not only on `single` posts.
$shared = 'single-post-shared-abc123';
$pages = $assets = array();
foreach (array('alpha', 'beta', 'gamma') as $slug) {
    $identity = hash('sha256', $slug);
    $page = array('source_path' => "$slug.html", 'post_type' => 'post', 'route' => array('path' => "/$slug"), 'route_template' => $shared, 'reconciliation_identity' => $identity, 'canonical_block_markup' => '', 'metadata' => array(), 'document_metadata' => array());
    if ('alpha' === $slug) $page['authored_stylesheet_template'] = 'single';
    $pages[] = $page;
    $scope = array('kind' => 'post', 'source_path' => "$slug.html", 'route_path' => $slug, 'reconciliation_identity' => $identity, 'front_page' => false);
    $assets[] = array('kind' => 'css', 'source' => 'route', 'source_path' => "assets/css/$slug.css", 'target_path' => "assets/assets/css/$slug.css", 'content_hash' => hash('sha256', ".$slug{color:red}"), 'scopes' => array($scope));
}
$lines = explode("\n", ThemeBootstrap::functionsPhp($assets, array(), array(), array(), array(), $pages));
$request = array_values(array_filter($lines, static fn (string $line): bool => 1 === preg_match('/^    \$blocks_engine_(?:page_id|page_identity|page_uri|page_scope|design_scope) = /', $line)));
$sheet = static function (string $slug) use ($lines): string {
    $found = array_values(array_filter($lines, static fn (string $line): bool => str_contains($line, "'assets/assets/css/$slug.css'") && str_contains($line, 'wp_enqueue_style')));
    if (1 !== count($found)) throw new RuntimeException("The $slug sheet has one enqueue.");
    return $found[0];
};
$run = static function (string $line, array $current) use ($request): bool {
    $GLOBALS['request'] = $current + array('type' => 'post', 'uri' => '');
    $GLOBALS['enqueued'] = array();
    eval(implode("\n", $request) . "\n" . $line);
    return array() !== $GLOBALS['enqueued'];
};
foreach (array('alpha', 'beta', 'gamma') as $slug) {
    $assert($run($sheet($slug), array('identity' => hash('sha256', $slug), 'template' => $shared)), "The $slug post loads its own CSS on its shared template.");
    $assert(!$run($sheet($slug), array('identity' => 'other', 'template' => $shared)), "Another post of the shared template does not load the $slug CSS.");
}
$assert($run($sheet('alpha'), array('identity' => 'new-post', 'template' => '')), 'A newly authored post on the single template borrows the lending post CSS.');
$assert(!$run($sheet('beta'), array('identity' => 'new-post', 'template' => '')), 'A newly authored post does not load CSS no post lent to single.');
fwrite(STDOUT, "post-authored-template-own-stylesheet: ok\n");
