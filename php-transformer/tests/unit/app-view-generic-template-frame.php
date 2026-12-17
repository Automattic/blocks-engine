<?php
declare(strict_types=1);

/**
 * A one-page app holds its site view (header, sections, footer) beside a
 * hidden app view a script swaps in. When the app view cannot move into a
 * template (it holds its own main landmark or a form), the front page keeps
 * its chrome in its content. The site view alone is still the frame of every
 * other template, so a page, post or 404 renders the shared header and footer.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$site = '<div class="site-view"><header class="masthead"><p>Acme School</p><button>Log in</button></header>'
    . '<section><h1>Welcome</h1><p>Intro copy</p></section><section><h2>News</h2><p>News copy</p></section>'
    . '<footer class="site-foot"><p>Foot copy</p></footer></div>';
$app = static fn(string $panel): string => '<div class="app-view is-hidden"><header class="app-bar"><h2>Dashboard</h2><button>Log out</button></header>' . $panel . '</div>';
$cases = array(
    'app view with its own main' => $app('<main class="panel"><h2>Panel</h2><p>Panel copy</p></main>'),
    'app view with a form' => $app('<div class="panel"><h2>Panel</h2><form class="note-form"><label>Note <input name="note"></label><button type="submit">Save</button></form></div>'),
);
foreach ($cases as $name => $view) {
    $html = '<!doctype html><html><head><style>.is-hidden{display:none}</style></head><body>' . $site . $view . '</body></html>';
    $plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray());
    $slugs = array();
    foreach ($plan['template_parts'] as $part) if (in_array($part['area'] ?? '', array('header', 'footer'), true)) $slugs[$part['area']] = (string) $part['slug'];
    if (2 !== count($slugs)) throw new RuntimeException($name . ': the site view gives a header and a footer part, got ' . json_encode($slugs));
    $templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
    foreach (array('page', 'single', '404', 'index') as $slug) {
        $markup = (string) ($templates[$slug] ?? '');
        foreach ($slugs as $area => $part) if (!str_contains($markup, '"slug":"' . $part . '"')) throw new RuntimeException($name . ': the ' . $slug . ' template places the ' . $area . ' part: ' . $markup);
        if (str_contains($markup, 'Dashboard')) throw new RuntimeException($name . ': the app view stays out of the ' . $slug . ' template: ' . $markup);
    }
    if (!str_contains((string) $templates['page'], 'wp:post-content')) throw new RuntimeException($name . ': the page template frames the post content.');
    if (str_contains((string) ($templates['front-page'] ?? ''), 'wp:template-part')) throw new RuntimeException($name . ': the front page renders its chrome once, from its content.');
    $front = (string) $plan['pages'][0]['canonical_block_markup'];
    foreach ($slugs as $area => $part) if (1 !== substr_count($front, '"slug":"' . $part . '"')) throw new RuntimeException($name . ': the front page content keeps its ' . $area . ' reference.');
    if (!str_contains($front, 'Dashboard')) throw new RuntimeException($name . ': the front page keeps its app view.');
}

echo "app-view-generic-template-frame: passed\n";
