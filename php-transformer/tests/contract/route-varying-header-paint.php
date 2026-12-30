<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// One header, with an image logo, is see-through over the banner of most pages
// and dark on a page without one. Rules that read each page's body class paint
// it, and every page shares its template part.
$header = '<header id="header"><a href="/"><img src="/logo.svg" alt="Site"></a><nav><ul><li><a href="/">Home</a></li><li><a href="/news/">News</a></li></ul></nav></header>';
$page = static fn(string $class, string $title): string => '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/s.css"></head><body class="' . $class . '">' . $header . '<main><h1>' . $title . '</h1><p>Body ' . $title . '</p></main><footer><p>Foot</p></footer></body></html>';
$box = static function (string $css) use ($page): string {
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        's.css' => $css,
        'logo.svg' => '<svg xmlns="http://www.w3.org/2000/svg" width="80" height="20"><rect width="80" height="20"/></svg>',
        'index.html' => $page('clear', 'Home'),
        'news/index.html' => $page('clear', 'News'),
        'post/index.html' => $page('plain', 'Post'),
    )))->toArray()['source_reports']['wordpress_site_plan'];
    $parts = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === $part['area']));
    if (1 !== count($parts)) throw new RuntimeException('expected one shared header, got ' . count($parts));
    $markup = $parts[0]['canonical_block_markup'];
    // The header's own block, not the menu inside it.
    return substr($markup, 0, (int) strpos($markup, '>', (int) strpos($markup, '<header')));
};

foreach (array('#212121', '#fff') as $color) {
    $varying = $box("#header{background-color:$color;padding:20px}.clear #header{background-color:transparent}");
    if (preg_match('/has-background|background-color|"background/', $varying)) {
        throw new RuntimeException('the shared header states a colour only some pages show: ' . $varying);
    }
    if (!str_contains($varying, 'padding-top')) throw new RuntimeException('the shared header lost its common padding');
}

// A colour every page shows stays an editable setting.
if (!str_contains($box('#header{background-color:#212121;padding:20px}'), 'has-background')) {
    throw new RuntimeException('a colour every page shows was dropped');
}

echo "Route-varying header paint contract passed\n";
