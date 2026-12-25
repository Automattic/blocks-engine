<?php
declare(strict_types=1);

/**
 * A landmark the page keeps is converted twice: once as a shell artifact and
 * once with the page. Its form's submit button must carry the same generated
 * classes in both copies. When the second copy lacked them, the site plan put
 * the artifact's copy on the page, the form binding still searched for the
 * other one, and the binding was dropped as unanchored.
 */

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDeclarations;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;

$state = static fn (string $type): string => ' ' . CaptureEvidence::NATIVE_CONTROL_STATE . '="' . htmlspecialchars((string) json_encode(array('version' => 1, 'kind' => 'input', 'rendered' => 'hidden' !== $type, 'type' => $type, 'value' => '', 'defaultValue' => '', 'checked' => false, 'defaultChecked' => false, 'indeterminate' => false)), ENT_QUOTES) . '"';
$page = static fn (string $title): string => '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>' . $title . '</title><link rel="stylesheet" href="/site.css"></head><body>'
    . '<main><h1>' . $title . '</h1><p>Body text for ' . $title . '.</p></main>'
    . '<footer class="footer"><p>Example Co.</p><form id="signup" action="/subscribe" method="post"><div class="row"><div class="group"><input type="text" name="email" placeholder="Email"' . $state('text') . '>'
    . '<div class="append"><button type="submit" class="btn btn-signup">Subscribe</button></div></div></div></form></footer></body></html>';
$css = 'footer{padding:20px;background:#333;color:#fff}.btn{display:inline-block;padding:8px 12px}.btn-signup{background:#0a5;color:#fff}.footer .btn-signup:hover{background:#083}button{margin:0}';

$failures = array();
foreach (array('one route' => array('index.html' => 'Home'), 'two routes' => array('index.html' => 'Home', 'about/index.html' => 'About')) as $label => $routes) {
    $files = array(array('path' => 'site.css', 'content' => $css));
    foreach ($routes as $path => $title) $files[] = array('path' => $path, 'content' => $page($title));
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];

    $unanchored = array_filter($plan['diagnostics'], static fn (array $row): bool => 'runtime_entity_binding_unanchored' === ($row['code'] ?? null));
    if (array() !== $unanchored) $failures[] = "{$label}: the footer form binding must anchor, got " . json_encode(array_values($unanchored)) . '.';
    $footers = array_filter($plan['template_parts'], static fn (array $part): bool => 'footer' === ($part['area'] ?? null));
    if (1 !== count($footers)) $failures[] = "{$label}: the routes must share one footer part, got " . count($footers) . '.';
    $markup = implode('', array_column($footers, 'canonical_block_markup'));
    $bindings = array();
    foreach (RuntimeDeclarations::materialize($plan['runtime_declarations'], $plan['runtime_records'] ?? array()) as $declaration) {
        if ('forms' !== ($declaration['type'] ?? null)) continue;
        foreach ($declaration['payload']['entities'] as $entity) foreach ($entity['bindings'] ?? array() as $binding) $bindings[] = $binding;
    }
    if (1 !== count($bindings)) $failures[] = "{$label}: one form binding must remain, got " . count($bindings) . '.';
    foreach ($bindings as $binding) if (!str_contains($markup, $binding['search_block_markup'])) $failures[] = "{$label}: the binding must name the markup the footer part carries.";
}

if (array() !== $failures) {
    fwrite(STDERR, "Kept landmark form binding contract failed:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}
echo "Kept landmark form binding contract passed.\n";
