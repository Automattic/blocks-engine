<?php
declare(strict_types=1);

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$evidence = htmlspecialchars((string) json_encode(array('attributes' => array('data-motion-enter' => array('before' => null, 'after' => 'done')))), ENT_QUOTES);
$files = array();
// The entry route is short and never triggered the entrance. It must not seed
// an evidence-free shared part when other routes observed the animation.
foreach (array('index.html', 'about.html', 'team.html') as $index => $path) {
    $entrance = 0 === $index ? '' : ' data-motion-enter="done" data-blocks-engine-capture-viewport-entrance="' . $evidence . '"';
    $files[$path] = '<!doctype html><html><head><title>Site</title><script>document.querySelectorAll("[data-blocks-engine-capture-viewport-entrance]").forEach(function(el){var c=JSON.parse(el.getAttribute("data-blocks-engine-capture-viewport-entrance"));el.setAttribute("data-motion-enter",c.attributes["data-motion-enter"].after);});</script></head><body><div id="app"><main><h1>Route ' . $index . '</h1></main><footer id="footer"><div id="reveal"' . $entrance . '>Shared footer</div></footer></div></body></html>';
}
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
$assert(isset($result['source_reports']['wordpress_site_plan']), 'A site plan is produced: ' . json_encode($result['source_reports']['wordpress_site_plan_diagnostics'] ?? array()));
$plan = $result['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);
$footers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'footer' === ($part['area'] ?? null)));
$assert(1 === count($footers), 'Exactly one footer part is extracted.');
$footer = $footers[0];
$sources = $footer['placement']['source_paths'] ?? array();
sort($sources);
$assert(array('about.html', 'index.html', 'team.html') === $sources, 'All three routes share the footer.');
$markup = $footer['canonical_block_markup'];
$assert(str_contains($markup, 'data-blocks-engine-capture-viewport-entrance=') && str_contains($markup, 'data-motion-enter="done"'), 'The shared part retains observed entrance evidence and its after state.');
foreach ($plan['templates'] as $template) {
    $assert(str_contains($template['canonical_block_markup'], '"slug":"' . $footer['slug'] . '"'), 'Every route template binds the shared footer.');
}

// Every route observed the same entrance, but the entry route's capture missed
// one startup canvas. The shared part keeps the copy that observed them all.
$canvases = array(array('width' => 320, 'height' => 738, 'started' => false), array('width' => 320, 'height' => 375, 'started' => false), array('width' => 320, 'height' => 200, 'started' => false));
$files = array();
foreach (array('index.html' => 2, 'about.html' => 3, 'team.html' => 2) as $path => $observed) {
    $evidence = htmlspecialchars((string) json_encode(array('attributes' => array('data-motion-enter' => array('before' => null, 'after' => 'done')), 'threshold' => array(0.15), 'startupContexts' => array_slice($canvases, 0, $observed))), ENT_QUOTES);
    $files[$path] = '<!doctype html><html><head><title>Site</title></head><body><main><h1>Route ' . $path . '</h1></main><footer><div id="reveal" data-motion-enter="done" data-blocks-engine-capture-viewport-entrance="' . $evidence . '">Shared footer</div></footer></body></html>';
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);
$footers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'footer' === ($part['area'] ?? null)));
$assert(1 === count($footers), 'Startup canvases do not split the shared footer.');
$assert(1 === preg_match('/<!-- wp:\S+ (\{.*?viewport-entrance.*?\}) -->|(<[^>]*viewport-entrance="[^>]*>)/', $footers[0]['canonical_block_markup'], $match), 'The shared footer keeps its entrance.');
$assert(str_contains(html_entity_decode(str_replace('\u0022', '"', $match[0])), '{"width":320,"height":200,"started":false}'), 'The shared footer keeps the member copy that observed every startup canvas: ' . $match[0]);
fwrite(STDOUT, "Viewport entrance shared footer contract passed.\n");
