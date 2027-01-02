<?php
declare(strict_types=1);

// Generated large-page contract pins the serialized blocks and WordPress site
// plan, not timings (which depend on the runner). It uses a reduced copy of the
// `tools/benchmarks/navigation-compilation.php` generator (two hamburger menus
// per document variant, 40 sections) so the test stays fast; the full-size
// fixture remains pinned by `php tools/benchmarks/navigation-compilation.php --contract`.
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$css = '.menu{display:flex;gap:12px}.menu a{color:#234;padding:4px}.tile{padding:8px}.tile p{color:#456}';
for ($i = 0; $i < 120; ++$i) {
	$css .= '.tile.kind-' . $i . ' p{margin:2px}';
}
$html = '<!doctype html><html><head><title>Compile benchmark</title><link rel="stylesheet" href="style.css"></head><body>';
foreach (array('desktop', 'mobile') as $variant) {
	$html .= '<div class="site-document-variant-' . $variant . '">';
	for ($i = 0; $i < 2; ++$i) {
		$id    = $variant . '-menu-' . $i;
		$html .= '<header><button aria-controls="' . $id . '" aria-expanded="false" aria-label="Menu"><span></span><span></span><span></span></button><nav id="' . $id . '"><ul class="menu">';
		for ($j = 0; $j < 4; ++$j) {
			$html .= '<li><a href="/page-' . $i . '-' . $j . '/">Page ' . $j . '</a></li>';
		}
		$html .= '</ul></nav></header>';
	}
	$html .= '<main>';
	for ($i = 0; $i < 40; ++$i) {
		$html .= '<section class="tile kind-' . ( $i % 120 ) . '"><h2>Heading ' . $i . '</h2><p>Ordinary page content.</p></section>';
	}
	$html .= '</main></div>';
}
$html  .= '</body></html>';
$result = ( new ArtifactCompiler() )->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html, 'style.css' => $css)))->toArray();
$output = array('serialized_blocks' => $result['serialized_blocks'], 'site_plan' => $result['site_plan'] ?? $result['source_reports']['wordpress_site_plan'] ?? null);
$hash   = hash('sha256', serialize($output));
// The singular root fallback changes functions.php and its derived hashes only.
// So do the compact stylesheet tables (#4550).
// A toggle probe no longer leaves a list-box arm that no emitted navigation carries.
// So does the presentation donor of generated views (#9379).
// Generated templates keep the page's 10px phone gutter (#9443).
// Each menu owns the colour its links share, and restates what its items inherited (#9550).
// The theme's h2 element states the look its headings render (#9573).
// Links without a decoration rule keep the browser's underline (#9810).
// Block style variations enqueue after Global Styles: one functions.php line (#6053).
// Generated navigation rules no longer state what a later rule always overrides.
// A class its compound already requires leaves the `:where()` beside it (selectors only).
// New entries take a titled, padded column where no layout was captured (#10089).
// Rules for the saved parts of native blocks fold in the support stylesheet.
// A page without a path is not the front page: two functions.php conditions.
// Delivery factors equal-specificity selector arms; blocks are unchanged.
// Navigation selectors no emitted menu can match are not delivered; blocks are unchanged.
// A style repeated across blocks is a named block style, stated once in theme.json (#10735).
// functions.php builds its large tables on use and names each part: that file only.
// The editor site-root gap correction changes only functions.php and its derived hashes.
if ('d86f222ef3642479e70c8c60a9e4a42a0271b2bbe2b50802da494f471ce226c9' !== $hash) {
	throw new RuntimeException('Generated fixture differs from pinned blocks/site plan: ' . $hash);
}
fwrite(STDOUT, "navigation compilation output contract passed\n");
