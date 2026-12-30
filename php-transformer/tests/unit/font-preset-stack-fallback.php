<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A bound font stack the preset already holds is not restated as the var()
// fallback on every rule (#6145): theme.json always defines the preset. A
// stack that differs from the preset stays the fallback. (`.alt` names the
// same typeface, so the root-restating class fonts may also yield to Global
// Styles, keeping the family only where an element would lose it.)
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$stack = '"Montserrat",-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Arial,sans-serif';
$source = '<style>body{font-family:' . $stack . '}'
    . '.title{font-family:' . $stack . ';color:#3c47aa}'
    . '.lead{font-family:' . $stack . ';font-weight:700}'
    . '.alt{font-family:"Montserrat",Georgia}</style>'
    . '<p class="title">Title</p><p class="lead">Lead copy</p><p class="alt">Alt copy</p><form method="post"><textarea class="title" name="m"></textarea><button>Send</button></form>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $source)))
    ->toArray()['source_reports']['wordpress_site_plan'];
$css = implode("\n", array_column($plan['assets'], 'content'));
$assert(1 === preg_match('/\.title[^{}]*\{[^}]*font-family:var\(--wp--preset--font-family--([a-z0-9-]+)\)/', $css, $match), 'The class font binds its preset without restating the stack: ' . $css);
$assert(!str_contains($css, 'var(--wp--preset--font-family--' . $match[1] . ',"Montserrat",-apple-system'), 'No rule restates the preset stack as its fallback: ' . $css);
$assert(str_contains($css, '-apple-system') || str_contains(json_encode($plan) ?: '', '-apple-system'), 'The stack itself stays in the design system');

// `Lato` and `Lato,sans-serif` look the same only while Lato loads. Without it
// the first shows the browser's default font, so it cannot use the other's preset (#10309).
foreach (array('@font-face{font-family:Lato;src:url(data:font/woff2;base64,AAAA)}' => 'var(--wp--preset--font-family--lato,Lato)', '' => 'Lato') as $face => $expected) {
    $source = '<style>' . $face . 'body{font:16px Georgia,serif}.usual{font-family:Lato,sans-serif}.short{font-family:Lato}</style>'
        . '<main><h1>Soup</h1><p class="usual">One long paragraph in the usual stack.</p><p class="usual">Another long paragraph.</p><p class="short">Short</p></main>';
    $css = implode("\n", array_column((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $source)))
        ->toArray()['source_reports']['wordpress_site_plan']['assets'], 'content'));
    $assert(str_contains($css, '.usual{font-family:var(--wp--preset--font-family--lato)}'), 'The usual stack keeps its preset: ' . $css);
    $assert(str_contains($css, '.short{font-family:' . $expected . '}'), 'The shorter stack should be ' . $expected . ': ' . $css);
}
echo "Font preset stack fallback passed\n";
