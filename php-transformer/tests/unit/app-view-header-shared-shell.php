<?php
declare(strict_types=1);

/**
 * A one-page app can hold two body-level views: the site view (header,
 * sections, footer) and an app view a script swaps in, with its own header
 * of a different design. The headers are not copies of one masthead, so the
 * site view's header, the one in the view that also holds the footer, is the
 * shared header part. The app view's header stays out of it.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$site = '<div class="site-view"><header class="masthead"><p>Acme School</p><button>Log in</button></header>'
    . '<section><h1>Welcome</h1><p>Intro copy</p></section><section><h2>News</h2><p>News copy</p></section>'
    . '<footer class="site-foot"><p>Foot copy</p></footer></div>';
$app = '<div class="app-view is-hidden"><header class="app-bar"><h2>Dashboard</h2><button>Log out</button></header>'
    . '<div><aside><p>Menu</p></aside><main><p>Panel</p></main></div></div>';
$cases = array(
    'app view after the site view' => '<div class="toast is-hidden"><p>Saved</p></div>' . $site . $app,
    'app view before the site view' => $app . $site,
);
foreach ($cases as $name => $body) {
    $html = '<!doctype html><html><head><style>.is-hidden{display:none}.masthead{position:sticky;top:0}</style></head><body>' . $body . '</body></html>';
    $plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray());
    $headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? '')));
    if (1 !== count($headers)) throw new RuntimeException($name . ': the site view header becomes one header part, got ' . json_encode(array_column($headers, 'slug')));
    $part = (string) $headers[0]['canonical_block_markup'];
    if (!str_contains($part, 'Acme School') || str_contains($part, 'Dashboard')) throw new RuntimeException($name . ': the header part holds the site header only: ' . $part);
    foreach ($plan['templates'] as $template) {
        if (!str_contains((string) $template['canonical_block_markup'], '"slug":"' . $headers[0]['slug'] . '"')) throw new RuntimeException($name . ': every template places the header part: ' . $template['slug']);
    }
    foreach ($plan['pages'] as $page) {
        if (str_contains((string) $page['canonical_block_markup'], 'Acme School')) throw new RuntimeException($name . ': the page content keeps no site header.');
    }
}

echo "app-view-header-shared-shell: passed\n";
