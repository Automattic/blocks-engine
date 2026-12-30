<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Automattic/blocks-engine#10542: a one-page site's <header> paints the menu bar
// and the opening section below it, so both stay inside it on that page.
$html = '<!doctype html><html lang="en"><head><title>Grill</title><style>nav{display:flex;gap:20px}header{background:#100b08;color:#fff}</style></head><body>'
    . '<header id="home"><div class="bar"><a href="#home">Grill</a><nav aria-label="Main"><a href="#menu">Menu</a><a href="#find">Find</a></nav></div><div class="intro"><h1>Over charcoal</h1></div></header>'
    . '<main><section id="menu"><h2>Menu</h2><p>Lamb</p></section></main></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array(array('path' => 'website/index.html', 'content' => $html))))->toArray()['source_reports']['wordpress_site_plan'];
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$parts = array_column($plan['template_parts'], 'canonical_block_markup', 'slug');

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$assert(1 === preg_match('~<header\b(?:(?!</header>).)*wp:navigation(?:(?!</header>).)*Over charcoal.*?</header>~s', $plan['pages'][0]['canonical_block_markup']), 'The page keeps the opening section inside its header.');
$assert(!str_contains($templates['front-page'], 'wp:template-part {"slug":"header"'), 'The front page does not render a second menu bar.');
$assert(str_contains($templates['404'], 'wp:template-part {"slug":"header"') && str_contains($parts['header'], 'wp:navigation') && !str_contains($parts['header'], 'Over charcoal'), 'The other templates take the menu bar alone.');

fwrite(STDOUT, "One-page header keeps its opening section\n");
