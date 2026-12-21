<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

// A print stylesheet that resets the body to black on white never renders on
// screen, so it must not keep the screen body colours away from Global
// Styles: the body background and text colour become theme.json defaults and
// yield from the theme stylesheet, while the print rule stays source-owned.
$compile = static function (string $css): array {
    $plan = (new ArtifactCompiler())->compile(array(
        'entrypoint' => 'index.html',
        'files' => array(
            'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="style.css"></head><body><main><h1>Title</h1><p>Text <a href="/x">link</a></p></main></body></html>',
            'style.css' => $css,
        ),
    ))->sourceReports['wordpress_site_plan'];
    $theme = array();
    $css = '';
    foreach ($plan['writes'] as $write) {
        if ('theme.json' === $write['target_path']) $theme = json_decode($write['payload']['data'], true);
        if (str_ends_with($write['target_path'], '.css')) $css .= $write['payload']['data'];
    }
    $screen = array();
    $print = array();
    (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $selector, string $body, array $ancestors) use (&$screen, &$print): void {
        if ('body' !== trim($selector)) return;
        foreach (CssRuleAnalyzer::declarationList($body) as $declaration) {
            if (!in_array($declaration['name'], array('color', 'background', 'background-color'), true)) continue;
            if (array() === $ancestors) $screen[] = $declaration['name'];
            elseif (str_contains(implode(' ', $ancestors), 'print')) $print[] = $declaration['name'];
        }
    });
    return array($theme, $screen, $print);
};

foreach (array(
    'tokens' => ':root{--paper:#faf8f2;--ink:#192b2b}body{margin:0;background:var(--paper);color:var(--ink);font-family:Arial,sans-serif}@media print{body{background:white;color:black}}',
    'literals' => 'body{margin:0;background-color:#faf8f2;color:#192b2b;font-family:Arial,sans-serif}@media print{body{background:#fff;color:#000}}',
) as $case => $source) {
    [$theme, $screen, $print] = $compile($source);
    foreach (array('background', 'text') as $key) {
        if (!isset($theme['styles']['color'][$key])) throw new RuntimeException("$case: body $key needs a Global Styles default despite a print-only body rule");
    }
    if (array() !== $screen) throw new RuntimeException("$case: screen body paint must yield to Global Styles, kept " . implode(', ', $screen));
    if (array() === $print) throw new RuntimeException("$case: the print body rule must stay source-owned");
}

// A screen media rule still varies the body colour on screen, so that colour
// stays source-owned.
[$theme] = $compile('body{margin:0;background-color:#faf8f2;color:#192b2b}@media (max-width:600px){body{color:#abcdef}}');
if (isset($theme['styles']['color']['text'])) throw new RuntimeException('A screen-conditional body colour must stay source-owned');

fwrite(STDOUT, "Body print colors passed\n");
