<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

// A source that paints its canvas on `html` under a transparent body gives that
// colour to Global Styles. No imported rule may then paint either element: one
// on body blocks the owner's edit, and one on html keeps the edit on body's own
// box, over the negative z-index layers.
$layers = 'body::before{content:"";position:fixed;inset:0;z-index:-1;background:linear-gradient(#c33,#33c)}';
$canvas = ':root{--bg:#0b1020}html{color-scheme:dark;background:#0b1020}body{margin:0;background:var(--bg);color:#102a43}html{color-scheme:light;background:#eaf4fc}body{background:transparent}' . $layers;
$compile = static function (string $css, ?string $second = null): array {
    $page = static fn(string $sheet): string => '<!doctype html><html><head><link rel="stylesheet" href="' . $sheet . '"></head><body><main><h1>Title</h1><p>Text</p></main></body></html>';
    $files = array('index.html' => $page('style.css'), 'style.css' => $css);
    if (null !== $second) $files += array('second.html' => $page('second.css'), 'second.css' => $second);
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->sourceReports['wordpress_site_plan'];
    $background = null;
    $rules = array();
    $layers = 0;
    foreach ($plan['writes'] as $write) {
        $data = $write['payload']['data'] ?? '';
        if ('theme.json' === $write['target_path']) {
            $theme = json_decode($data, true);
            $background = $theme['styles']['color']['background'] ?? null;
            $palette = array_column($theme['settings']['color']['palette'] ?? array(), 'color', 'slug');
            if (is_string($background)) $background = $palette[str_replace('var:preset|color|', '', $background)] ?? $background;
        }
        // The editor canvas copy (`*.editor-canvas.css`) is one of these files.
        if (!str_ends_with($write['target_path'], '.css')) continue;
        (new CssStylesheetTransformer())->visitStyleRules($data, static function (string $prelude, string $body, array $ancestors) use (&$rules, &$layers): void {
            if (in_array('@media print', $ancestors, true)) return;
            foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector) {
                $paints = array() !== CssRuleAnalyzer::declarations($body, array('background', 'background-color', 'background-image'));
                if ($paints && 1 === preg_match('/^(?:html|:root|(?:(?:html|:root)\s+)?body)(?:[.\[][^\s:]*)?$/', trim($selector))) $rules[trim($selector)] = true;
                if ($paints && 'body::before' === trim($selector)) ++$layers;
            }
        });
    }
    return array($background, array_keys($rules), $layers);
};

foreach (array(
    'one page' => array($canvas, null),
    'every page on the same html canvas' => array($canvas, 'html{background-color:#eaf4fc}h1{color:#123456}'),
    'an html canvas beside a page painting body alike' => array($canvas, 'body{background:#eaf4fc}h1{color:#123456}'),
    'a print background' => array($canvas . '@media print{body{background:#fff}}', null),
) as $case => [$css, $second]) {
    [$background, $rules, $painted] = $compile($css, $second);
    if ('#eaf4fc' !== $background) throw new RuntimeException($case . ': the html canvas colour must be the Global Styles background, got ' . var_export($background, true));
    if (array() !== $rules) throw new RuntimeException($case . ': no imported rule may paint html or body, got ' . implode(', ', $rules));
    if (0 === $painted) throw new RuntimeException($case . ': the generated layer must keep its paint');
}

// Global Styles cannot state these canvases, so the source keeps html and the
// body stays transparent above it.
foreach (array(
    'an image' => array('html{background:#eaf4fc url(paper.png)}' . $layers, null),
    'a viewport variant' => array($canvas . '@media(max-width:600px){html{background:#fff}}', null),
    'a colour scheme' => array('html{background:light-dark(#eaf4fc,#0b1020)}' . $layers, null),
    'a state' => array($canvas . 'body:hover{background:#000}', null),
    'an important rule' => array('html{background:#eaf4fc!important}' . $layers, null),
    'a page with another canvas' => array($canvas, 'html{background:#fce4ea}h1{color:#123456}'),
) as $case => [$css, $second]) {
    [, $rules] = $compile($css, $second);
    if (array() === array_filter($rules, static fn(string $rule): bool => str_starts_with($rule, 'html')) || !in_array(':root body', $rules, true)) throw new RuntimeException($case . ': the source must keep its html canvas and transparent body, got ' . implode(', ', $rules));
}

fwrite(STDOUT, "Html canvas live background passed\n");
