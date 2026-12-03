<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;

$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};

// Route stylesheet copies exist to keep the CSS each route loads within
// theme_css_weight (issue #6145). Three pages share one sheet and each uses
// a slightly different subset of its rules. When every page stays well under
// that limit with the whole sheet, near-full copies of it only multiply the
// theme's CSS files and bytes (proportionate_assets): each page loads the
// shared sheet. When a page would exceed the limit, it keeps its copy.
$compile = static function (int $mediaRules): array {
    $pages = array('awards' => 'Awards', 'contact' => 'Contact', 'about' => 'About');
    $css = '';
    for ($i = 0; $i < 60; ++$i) $css .= '.panel-' . $i . '{margin-top:' . ($i + 1) . 'px;padding:' . ($i % 7) . 'px ' . ($i % 5) . 'px;border-bottom:1px solid #' . sprintf('%06x', $i * 4099) . "}\n";
    foreach ($pages as $slug => $_) {
        for ($i = 0; $i < 40; ++$i) $css .= '.' . $slug . '-item-' . $i . '{margin-top:' . ($i + 2) . 'px;padding:' . ($i % 3) . 'px ' . ($i % 9) . 'px;border-top:2px dotted #' . sprintf('%06x', $i * 7919) . "}\n";
    }
    for ($i = 0; $i < $mediaRules; ++$i) $css .= '@media (min-width:' . (300 + $i) . 'px){.panel-0{padding-left:' . ($i % 40) . 'px;margin-bottom:' . $i . 'px;border-left:' . ($i % 9) . 'px solid #' . sprintf('%06x', $i * 31) . "}}\n";
    $files = array('site.css' => $css);
    foreach ($pages as $slug => $title) {
        $body = '';
        for ($i = 0; $i < 60; ++$i) $body .= '<p class="panel-' . $i . '">Example Org panel ' . $i . '</p>';
        for ($i = 0; $i < 40; ++$i) $body .= '<p class="' . $slug . '-item-' . $i . '">' . $title . ' item ' . $i . '</p>';
        $files[$slug . '.html'] = '<html><head><title>' . $title . '</title><link rel="stylesheet" href="/site.css"></head><body><main>' . $body . '</main></body></html>';
    }
    return (new ArtifactCompiler())->compile(array('entrypoint' => 'awards.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
};

foreach (array('within budget' => array(0, false), 'over budget' => array(800, true)) as $case => [$mediaRules, $copied]) {
    $plan = $compile($mediaRules);
    $sheets = array_values(array_filter($plan['assets'], static fn(array $asset): bool => 'css' === $asset['kind'] && str_starts_with(basename($asset['target_path']), 'site.')));
    $copies = array_filter($sheets, static fn(array $asset): bool => str_contains($asset['target_path'], '.route-'));
    $shared = array_values(array_diff_key($sheets, $copies));
    $assert(1 === count($shared), $case . ': one shared author sheet');
    $assert($copied === (array() !== $copies), $case . ': ' . count($copies) . ' route copies of the shared sheet');
    foreach ($plan['pages'] as $page) {
        $loaded = array_column(ThemeBootstrap::documentStylesheets($plan, $page['source_path']), 'target_path');
        $assert($copied !== in_array($shared[0]['target_path'], $loaded, true), $case . ': ' . $page['source_path'] . ' loads ' . implode(', ', $loaded));
    }
}
echo "Route unneeded stylesheet copies passed\n";
