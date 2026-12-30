<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

// A bare `h2{color}` rule states the h2 element colour, which theme.json
// carries as `elements.h2`. Global Styles prints it as a bare `h2` rule before
// the theme stylesheet, so a retained matching author colour would win over
// every Global Styles heading-colour edit.
$compile = static function (string $css): array {
    $plan = (new ArtifactCompiler())->compile(array(
        'entrypoint' => 'index.html',
        'files' => array(
            'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="style.css"></head><body><main><h1>Title</h1><h2>About</h2><p>Text</p><h2 class="note">Films</h2><p>Text</p></main></body></html>',
            'style.css' => 'body{margin:0;background:#ffffff;color:#222222}' . $css,
        ),
    ))->sourceReports['wordpress_site_plan'];
    $theme = $colors = array();
    foreach ($plan['writes'] as $write) {
        if ('theme.json' === $write['target_path']) $theme = json_decode($write['payload']['data'], true);
        if (str_ends_with($write['target_path'], '.css')) (new CssStylesheetTransformer())->visitStyleRules($write['payload']['data'], static function (string $selector, string $body) use (&$colors): void {
            foreach (CssRuleAnalyzer::declarationList($body) as $declaration) if ('color' === $declaration['name']) $colors[trim($selector)] = $declaration['value'];
        });
    }
    return array($theme['styles']['elements']['h2']['color']['text'] ?? null, $colors);
};

[$default, $colors] = $compile('h2{color:#9e9e9e;letter-spacing:1px}');
if (null === $default) throw new RuntimeException('The bare h2 colour must be the h2 element default.');
if (isset($colors['h2'])) throw new RuntimeException('The bare h2 colour must yield to Global Styles, kept ' . json_encode($colors));

[, $colors] = $compile('h2{color:#111111}h2{color:#9e9e9e}');
if (isset($colors['h2'])) throw new RuntimeException('The colour the bare h2 rule overrides must not show, kept ' . json_encode($colors));

// Yielding would let another rule of the same weight show.
[, $colors] = $compile('h2:where(.note){color:#111111}h2{color:#9e9e9e}');
if (!isset($colors['h2'])) throw new RuntimeException('A heading colour hiding a competing rule stays source-owned.');

[, $colors] = $compile('h2{color:#9e9e9e !important}');
if (array() === preg_grep('/^h2(?![\w-])/', array_keys($colors))) throw new RuntimeException('An important heading colour stays source-owned.');

echo "Heading element color passed\n";
