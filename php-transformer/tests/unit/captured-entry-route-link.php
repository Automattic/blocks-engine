<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Public compiler coverage: the deployment URL is not an artifact directory.
$result = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'website/index.html',
    'provenance' => array('source_url' => 'https://source.example/portfolio/'),
    'files' => array(
        'website/index.html' => '<main><h1>Home</h1><a href="/portfolio">Home</a></main>',
        'website/about.html' => '<main><h1>About</h1><a href="https://source.example/portfolio/?ref=nav#top">Home</a><a href="/portfolio/">Root</a><a href="https://other.example/portfolio/">External</a><a href="/portfolio-extra">Other</a></main>',
    ),
))->toArray();
$plan = $result['source_reports']['wordpress_site_plan'];
$links = array();
foreach ($plan['pages'] as $page) {
    $dom = new DOMDocument();
    @$dom->loadHTML($page['canonical_block_markup']);
    foreach ($dom->getElementsByTagName('a') as $anchor) {
        $links[$page['source_path']][] = $anchor->getAttribute('href');
    }
}
if (array('/') !== ($links['website/index.html'] ?? null)
    || array('/?ref=nav#top', '/', 'https://other.example/portfolio/', '/portfolio-extra') !== ($links['website/about.html'] ?? null)) {
    throw new RuntimeException('Captured entry URLs must resolve to the entry route, preserving suffixes and foreign origins: ' . json_encode($links));
}
echo "Captured entry route link passed\n";

// A captured overlay keeps absolute links, so pages below the deployment directory
// must resolve too. A document that really has that path wins, and a page the
// capture lacks is not guessed.
$result = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'website/index.html',
    'provenance' => array('source_url' => 'https://source.example/portfolio/'),
    'files' => array(
        'website/index.html' => '<main><h1>Home</h1><a href="https://source.example/portfolio/about?ref=nav#top">About</a><a href="/portfolio/caf%C3%A9">Café</a><a href="/portfolio/own">Own</a><a href="/portfolio/missing">Missing</a><a href="https://other.example/portfolio/about">External</a></main>',
        'website/about/index.html' => '<main><h1>About</h1></main>',
        'website/caf%C3%A9/index.html' => '<main><h1>Café</h1></main>',
        'website/own/index.html' => '<main><h1>Own</h1></main>',
        'website/portfolio/own/index.html' => '<main><h1>Nested own</h1></main>',
    ),
))->toArray();
$plan = $result['source_reports']['wordpress_site_plan'];
$home = array_column($plan['pages'], 'canonical_block_markup', 'source_path')['website/index.html'];
preg_match_all('/href="([^"]*)"/', $home, $hrefs);
$expected = array('/about?ref=nav#top', '/cafe', '/portfolio/own', '/portfolio/missing', 'https://other.example/portfolio/about');
if ($expected !== $hrefs[1]) {
    throw new RuntimeException('Links below the source directory must resolve to captured routes: ' . json_encode($hrefs[1]));
}
echo "Captured directory page links passed\n";
