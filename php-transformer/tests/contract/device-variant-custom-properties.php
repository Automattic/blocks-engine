<?php
declare(strict_types=1);

/**
 * A device variant's wrapper states custom properties in its style attribute.
 * As a Group it states them in a generated rule, which has to win and lose
 * against the same author rules as the attribute did. Writes the source page
 * and the rendered one for tests/unit/device-variant-custom-properties-browser.mjs.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$visibility = '<style data-blocks-engine-capture-device-visibility="">html[data-blocks-engine-capture-selected-document="mobile"] [data-blocks-engine-capture-device-only]:not([data-blocks-engine-capture-device-only="mobile"]),html[data-blocks-engine-capture-selected-document="mobile"] [data-blocks-engine-capture-device-hide~="mobile"],html:not([data-blocks-engine-capture-selected-document]) [data-blocks-engine-capture-device-only]{display:none!important}</style>';
$css = '.bar{--size:100px;--gap:3px!important;--track:1px}.bar.bar.bar.bar.bar{--size:200px}#desk{--size:300px}body #desk.bar{--track:2px}body div #phone#phone{--size:400px}'
    . '@media(max-width:600px){#desk{--size:500px}}.bar>p{max-width:var(--size);margin-top:var(--gap);letter-spacing:var(--track)}';
$bar = static fn (string $id, string $variant, string $style): string => '<header id="' . $id . '" class="bar" style="' . $style . '" data-blocks-engine-capture-' . $variant . '="mobile"><p>Copy ' . $id . '</p><nav><a href="/">Home</a><a href="/about/">About</a></nav></header>';
$chrome = '<div>' . $bar('phone', 'device-only', '--size: 320px;--gap: 9px') . $bar('desk', 'device-hide', '--size: 940px;--gap: 9px;--track: 4px') . '</div>';
$files = array();
foreach (array('index.html' => 'Home', 'about/index.html' => 'About', 'team/index.html' => 'Team') as $path => $title) {
    $files[$path] = "<!doctype html><html><head><title>{$title}</title>{$visibility}<style>{$css}</style></head><body>" . ('about/index.html' === $path ? $chrome : '') . "<main><h1>{$title}</h1><p>Text</p></main></body></html>";
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$pages = array_column($plan['pages'], 'canonical_block_markup', 'source_path');
$markup = (string) $pages['about/index.html'];
if (str_contains($markup, '/layout-shell ')) throw new RuntimeException('The variants must be Groups here.');
if (str_contains($markup, '--size')) throw new RuntimeException('A Group has no attribute for custom properties.');

$sheets = array('before-author' => '', '' => '', 'after-author' => '');
foreach ($plan['assets'] as $asset) {
    if ('css' !== ($asset['kind'] ?? null) || 'editor' === ($asset['stylesheet_target'] ?? 'both')) continue;
    $scopes = $asset['scopes'] ?? array();
    if (array() !== $scopes && array() === array_filter($scopes, static fn (array $scope): bool => 'global' === $scope['kind'] || 'about/index.html' === ($scope['source_path'] ?? null))) continue;
    $placement = (string) ($asset['stylesheet_placement'] ?? '');
    $sheets[isset($sheets[$placement]) ? $placement : ''] .= '<style>' . $asset['content'] . '</style>';
}
$native = '<!doctype html><html><head>' . implode('', $sheets) . '</head><body>' . preg_replace('/<!--.*?-->/s', '', $markup) . '</body></html>';
$artifact = getenv('DEVICE_VARIANT_PROPERTIES_ARTIFACT');
if (is_string($artifact) && '' !== $artifact) file_put_contents($artifact, json_encode(array('source' => $files['about/index.html'], 'native' => $native), JSON_THROW_ON_ERROR));

echo "Device variants state their custom properties as Groups.\n";
