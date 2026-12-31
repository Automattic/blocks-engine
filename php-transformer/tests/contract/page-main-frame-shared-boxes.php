<?php
declare(strict_types=1);

/**
 * The boxes every page repeats between its main and its sections belong to
 * the template.
 *
 * A builder can nest a page's sections in plain boxes below the main. Those
 * every page repeats move to the page template with the main; a box that names
 * its page stays in that page's content, and so does everything else when no
 * other page repeats the main.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void { if (! $condition) throw new RuntimeException($message); };

$compile = static function (array $bodies): array {
    $files = array();
    foreach ($bodies as $name => $body) {
        $files[$name . '.html'] = '<!doctype html><html><head><title>' . ucfirst($name) . '</title><style>.stack{display:grid}.stack>.sheet{grid-area:1/1/2/2}.sheet{padding:10px}</style></head><body>'
            . '<header class="masthead"><p>Brand</p></header>' . $body . '<footer class="colophon"><p>Shared footer</p></footer></body></html>';
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    WordPressSitePlan::assertValid($plan);
    return array(array_column($plan['pages'], 'canonical_block_markup', 'slug'), ThemeTemplates::rendered($plan));
};
$sections = static fn (string $title): string => '<section><h1>' . $title . '</h1><p>First</p></section><section><h2>More</h2><p>Second</p></section>';
$boxed = static fn (string $name): string => '<main id="pages"><div class="stack" id="stack"><div class="sheet" id="sheet-' . $name . '">' . $sections(ucfirst($name)) . '</div></div></main>';

[$pages, $templates] = $compile(array('index' => $boxed('index'), 'about' => $boxed('about'), 'team' => $boxed('team')));
foreach (array('about', 'team') as $name) {
    $assert(! str_contains($pages[$name], '<main') && ! str_contains($pages[$name], 'id="stack"'), $name . ' content still holds the boxes every page repeats: ' . $pages[$name]);
    $assert(1 === substr_count($pages[$name], 'id="sheet-' . $name . '"') && 2 === substr_count($pages[$name], '<section'), $name . ' content keeps its own box and its sections: ' . $pages[$name]);
}
foreach (array('page', 'front-page') as $slug) {
    $assert(1 === preg_match('~<main id="pages"[^>]*>\s*<!-- wp:group \{[^>]*-->\s*<div id="stack"[^>]*>\s*<!-- wp:post-content [^>]*/-->\s*</div>\s*<!-- /wp:group -->\s*</main>~', $templates[$slug] ?? ''), $slug . ' template holds the main and the shared box around the content: ' . ($templates[$slug] ?? 'none'));
}

// A main no other page repeats stays whole, as does one whose boxes end in prose.
[$alone] = $compile(array('index' => '<main>' . $sections('Home') . '</main>', 'about' => $boxed('about')));
$assert(str_contains($alone['about'], '<main') && str_contains($alone['about'], 'id="stack"'), 'boxes only one page has stay in its content: ' . $alone['about']);
$prose = static fn (string $name): string => '<main id="pages"><div class="stack" id="stack"><h1>' . ucfirst($name) . '</h1><p>Text</p></div></main>';
[$columns] = $compile(array('index' => $prose('index'), 'about' => $prose('about'), 'team' => $prose('team')));
$assert(str_contains($columns['about'], '<main'), 'a prose column stays page content: ' . $columns['about']);

echo "page-main-frame-shared-boxes: ok\n";
