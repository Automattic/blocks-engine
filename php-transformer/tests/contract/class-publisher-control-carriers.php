<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\BindingAnchors;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ClassPublisher;

/**
 * A submit control's `control_carrier_classes` is the class list a form
 * provider writes on the button it renders, a copy of classes the shipped
 * control carries. Publishing renames it with them instead of pinning every
 * class it names: `blocks-engine-role-control`, carried by every button on a
 * site, kept its internal name site-wide because one form's submit named it.
 */

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};

$html = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Contact</title>'
    . '<style>.cta{display:inline-block;padding:10px 20px;background:blue;color:white}.box{padding:24px}</style></head>'
    . '<body><main><div class="box"><p>Box text</p><a class="cta" href="https://example.com/">Go</a></div>'
    . '<form class="box" action="https://example.com/s" method="post"><input type="email" name="email" aria-label="Email"><button class="cta" type="submit">Submit</button></form>'
    . '</main></body></html>';

$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html), 'class_namespace' => 'acme'))->toWordPressSitePlanView()['wordpress_site_plan'];
$assert(!array_filter($plan['diagnostics'], static fn (array $diagnostic): bool => ClassPublisher::DIAGNOSTIC === ($diagnostic['code'] ?? null)), 'The plan publishes without falling back.');
$map = $plan[ClassPublisher::MAP_KEY];

$carriers = static function (mixed $value) use (&$carriers): array {
    if (!is_array($value)) return array();
    $found = is_array($value['control_carrier_classes'] ?? null) ? array($value['control_carrier_classes']) : array();
    foreach ($value as $child) $found = array_merge($found, $carriers($child));
    return $found;
};
$runtime = $carriers(array($plan['runtime_declarations'], $plan['runtime_records'] ?? array(), $plan['runtime_entity_records']));
$fallback = $carriers($plan['quality']['fallbacks'] ?? array());
$assert(array() !== $runtime && array() !== $fallback, 'The submit control declares its carrier classes in the runtime entity and its fallback.');

$assert(isset($map['blocks-engine-role-control']), 'The control role class is published, not pinned by the carrier list.');
foreach (array_merge($runtime, $fallback) as $list) {
    foreach ($list as $class) {
        $assert(1 !== preg_match('/^(?:blocks-engine-|be-)/', $class), 'A carrier class keeps an engine name: ' . $class);
    }
    $assert(in_array($map['blocks-engine-role-control'], $list, true), 'The carrier list names the published control role class.');
}

// The published page carries the same names the provider writes, so the
// published stylesheets select the rendered submit like the page's links.
$page = $plan['pages'][0]['canonical_block_markup'];
$assert(!str_contains($page, 'blocks-engine-role-control'), 'The page names no internal control role class.');
$assert(str_contains($page, $map['blocks-engine-role-control']), 'The page carries the published control role class.');
BindingAnchors::assertAnchored(BindingAnchors::anchoredDeclarations($plan, $plan['runtime_records'] ?? array(), $plan['runtime_entity_records']), $plan['pages'], $plan['template_parts'], $plan['assets']);

echo "class-publisher-control-carriers: ok\n";
