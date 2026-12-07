<?php
declare(strict_types=1);

/**
 * Only the entry route's CSS names `input` in a type selector, so only its
 * footer form controls get a source tag marker. The marker is a selector hook
 * and does nothing on routes whose rules never name it. The footer, form and
 * all, must still become one shared part referenced by every template, with
 * one form binding per device document.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$html = (string) file_get_contents(dirname(__DIR__) . '/fixtures/device-split-footer-form.html');
$entry = str_replace('</head>', '<style>main :not(input){outline:0}</style></head>', $html);
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $entry,
    'about/index.html' => str_replace('<title>Home</title>', '<title>About</title>', $html),
)))->toArray()['source_reports']['wordpress_site_plan'];

$failures = array();
if (!str_contains($entry, ':not(input)') || $entry === $html) $failures[] = 'Fixture: only the entry route carries the type selector.';
$footers = array_values(array_filter($plan['template_parts'], static fn (array $part): bool => 'footer' === ($part['slug'] ?? null)));
if (1 !== count($footers) || 'shared_shell' !== ($footers[0]['placement']['kind'] ?? null)) $failures[] = 'The footer must be one shared_shell part.';
foreach ($plan['template_parts'] as $part) if ('inline_shared_shell' === ($part['placement']['kind'] ?? null)) $failures[] = "Part {$part['slug']} must not be placed inline in page content.";
foreach ($plan['diagnostics'] as $diagnostic) if ('wordpress_site_plan_shell_retained_runtime_binding' === ($diagnostic['code'] ?? null)) $failures[] = 'The footer must not be retained for its form binding.';
foreach ($plan['templates'] as $template) if (!str_contains($template['canonical_block_markup'], '"slug":"footer"')) $failures[] = "Template {$template['slug']} must reference the footer part.";
foreach ($plan['pages'] as $page) if (str_contains($page['canonical_block_markup'], 'Example Co.') || str_contains($page['canonical_block_markup'], '<form')) $failures[] = "{$page['source_path']} must not keep footer content.";
$bindings = 0;
foreach ($plan['runtime_declarations'] as $declaration) {
    if ('forms' !== ($declaration['type'] ?? null)) continue;
    foreach ($declaration['payload']['entities'] ?? array() as $entity) $bindings += count($entity['bindings'] ?? array());
}
if (2 !== $bindings) $failures[] = "One form binding per device document must remain, got {$bindings}.";

if (array() !== $failures) throw new RuntimeException(implode("\n", array_unique($failures)));
echo "shared-footer-form-source-tag-marker: passed\n";
