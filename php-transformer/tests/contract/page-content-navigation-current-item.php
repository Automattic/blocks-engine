<?php
declare(strict_types=1);

/**
 * A menu inside a page's own content is saved per page, so each page keeps the
 * current item its source painted. The same menu in shared chrome rests.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message, string $detail = ''): void {
    if (! $condition) {
        throw new RuntimeException($message . ('' === $detail ? '' : "\n" . substr($detail, 0, 2000)));
    }
};

$menu = static fn(string $served): string => '<ul><li class="label">About</li>' . implode('', array_map(
    static fn(string $slug): string => '<li class="entry' . ($slug === $served ? ' active-link' : '') . '"><a href="/' . $slug . '/">' . ucfirst($slug) . '</a></li>',
    array('team', 'work')
)) . '</ul>';
$page = static fn(string $served): string => '<!doctype html><html><head><style>nav a{color:#aaa}nav .active-link a{color:#111}</style></head><body>'
    . '<header><nav class="site">' . $menu($served) . '</nav></header>'
    . '<main><nav class="section">' . $menu($served) . '</nav><h1>' . ucfirst($served) . '</h1><p>Text ' . $served . '</p></main></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $page('home'),
    'team/index.html' => $page('team'),
    'work/index.html' => $page('work'),
)))->toArray()['source_reports']['wordpress_site_plan'];

$current = array();
foreach ($plan['pages'] as $row) {
    preg_match_all('/active-link[^>]*><a href="\/(\w+)/', (string) $row['canonical_block_markup'], $matches);
    $current[] = implode(',', $matches[1]);
}
sort($current);
$assert(array('', 'team', 'work') === $current, 'Each page keeps the current item of the menu in its own content.', (string) json_encode($current));
$assert(! str_contains((string) json_encode($plan['template_parts'] ?? array()), 'active-link'), 'The shared header rests.', (string) json_encode($plan['template_parts'] ?? array()));

echo "page-content-navigation-current-item contract passed\n";
