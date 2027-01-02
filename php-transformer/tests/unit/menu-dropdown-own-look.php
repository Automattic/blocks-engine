<?php
declare(strict_types=1);

// A drop-down in a menu keeps its own look: its arrow stays in the row with its
// label, and the page's FAQ rules for `details` and `summary` stay off it.
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$compile = static function (string $css, string $body): array {
    $html = '<!doctype html><html><head><style>' . $css . '</style></head><body>' . $body . '</body></html>';
    $plan = ( new ArtifactCompiler() )->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray();
    return array( (string) ( $plan['serialized_blocks'] ?? '' ), implode("\n", array_column($plan['assets'] ?? array(), 'content')) );
};
$failures = array();
$arrow = '<svg viewBox="0 0 16 16" width="14" height="14"><path d="m3 6 5 5 5-5"/></svg>';
$dropdown = '<div class="dropdown"><button id="shop" aria-expanded="false" aria-controls="list">Shop ' . $arrow . '</button><div id="list" hidden><a href="#all">All jars</a><a href="#jam">Jams</a></div></div>';
$menu = '<header><a href="#">Brand</a><button aria-label="Menu" aria-expanded="false" aria-controls="nav">Menu</button><nav id="nav" aria-label="Main">' . $dropdown . '<a href="#kitchen">Our kitchen</a><a href="#faq">FAQs</a></nav></header>';

[ $blocks, $css ] = $compile('nav{display:flex;gap:30px}#shop{display:flex;align-items:center;gap:8px;border:0;background:none}#list[hidden]{display:none}', $menu . '<main><p>Body</p></main>');
if ( ! str_contains($blocks, 'wp:navigation-submenu') ) {
    $failures[] = 'the drop-down becomes a submenu';
}
if ( 1 !== preg_match('/\.blocks-engine-submenu-icon-[a-f0-9]+:not\(\.is-menu-open \*\)\{display:flex;align-items:center;column-gap:8px\}/', $css) ) {
    $failures[] = 'the submenu item lays its label and arrow out in the row the button had';
}

$faq = '<main><h2>Questions</h2><details><summary>How long?</summary><p>Ten days.</p></details></main>';
[ $blocks, $css ] = $compile('details{border-bottom:1px solid #ccc;padding:18px 0}summary:after{content:"+"}#list[hidden]{display:none}', '<header>' . $dropdown . '</header>' . $faq);
if ( 1 !== preg_match_all('/<details class="[^"]*blocks-engine-made-details/', $blocks) || 2 !== substr_count($blocks, '<!-- wp:details') ) {
    $failures[] = 'only the drop-down made into details is marked: ' . $blocks;
}
foreach ( array( 'details:not(:where(.blocks-engine-made-details)){border-bottom:1px solid #ccc', 'summary:not(:where(.blocks-engine-made-details>*)):after{content:"+"}' ) as $rule ) {
    if ( ! str_contains($css, $rule) ) {
        $failures[] = 'missing ' . $rule;
    }
}
[ $blocks ] = $compile('#list[hidden]{display:none}', '<header>' . $dropdown . '</header><main><p>Body</p></main>');
if ( str_contains($blocks, 'blocks-engine-made-details') ) {
    $failures[] = 'no mark without rules for details';
}
if ( array() !== $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "Menu dropdown own look passed\n";
