<?php
declare(strict_types=1);

/**
 * Four routes share a footer whose form keeps a "Thanks" status line hidden
 * until it is submitted. Every route hides it on both device documents. The
 * inner routes load one shared stylesheet that gates the rule to both
 * documents at once; the entry route carries page-only style overrides, so
 * its capture writes the same rule as two single-document rules instead.
 * The device-document gate is capture scaffolding, not the form: the form is
 * the same entity on every route, so every route shares the footer part and
 * no template keeps the footer inline.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$gate = static fn (string ...$devices): string => ':where(' . implode(',', array_map(static fn (string $device): string => '[data-blocks-engine-capture-device-document="' . $device . '"]', $devices)) . ')';
$document = static fn (string $device, string $title): string => '<div class="data-blocks-engine-capture-' . $device . '-document" data-blocks-engine-capture-device-document="' . $device . '" data-blocks-engine-capture-document-scope="">'
    . '<header><nav><a href="/">Home</a> <a href="/about/">About</a> <a href="/work/">Work</a> <a href="/contact/">Contact</a></nav></header>'
    . '<main><h1>' . $title . '</h1><p>Body text for ' . $title . '.</p></main>'
    . '<footer><p>© 2026 Example Co.</p><form action="/subscribe" method="post"><label for="email-' . $device . '">Email</label><input id="email-' . $device . '" type="email" name="email"><button type="submit">Subscribe</button><p class="thanks">Thanks for subscribing!</p></form></footer>'
    . '</div>';
$page = static fn (string $title, string $head): string => '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>' . $title . '</title><style>body{margin:0}header,footer{padding:20px;background:#333;color:#fff}</style>' . $head . '</head><body>'
    . $document('desktop', $title) . $document('mobile', $title)
    . '</body></html>';
$shared = '<link rel="stylesheet" href="/assets/hide.css">';
$entry = '<style>' . $gate('mobile') . ' .menu{--menu-height:542px}' . $gate('mobile') . ' .thanks{visibility:hidden !important}</style>'
    . '<style>' . $gate('desktop') . ' .thanks{visibility:hidden !important}</style>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'assets/hide.css' => $gate('desktop', 'mobile') . ' .thanks{visibility:hidden !important}',
    'index.html' => $page('Home', $entry),
    'about/index.html' => $page('About', $shared),
    'work/index.html' => $page('Work', $shared),
    'contact/index.html' => $page('Contact', $shared),
)))->toArray()['source_reports']['wordpress_site_plan'];

$failures = array();
$hidden = array();
foreach ($plan['runtime_declarations'] as $declaration) {
    if ('forms' !== ($declaration['type'] ?? null)) continue;
    foreach ($declaration['payload']['entities'] ?? array() as $entity) {
        array_walk_recursive($entity, static function (mixed $value, string|int $key) use (&$hidden): void {
            if ('selector' === $key && is_string($value) && str_contains($value, '.thanks')) $hidden[$value] = true;
        });
    }
}
if (array() === $hidden) $failures[] = 'The form entity must report its status line as hidden, by a device-gated rule.';
$footers = array_values(array_filter($plan['template_parts'], static fn (array $part): bool => 'footer' === ($part['slug'] ?? null)));
if (1 !== count($footers) || 'shared_shell' !== ($footers[0]['placement']['kind'] ?? null)) $failures[] = 'The footer must be one shared_shell part.';
if (!str_contains((string) ($footers[0]['canonical_block_markup'] ?? ''), 'Example Co.')) $failures[] = 'The shared footer part must carry the footer copy.';
foreach ($plan['pages'] as $page) if (str_contains((string) ($page['canonical_block_markup'] ?? ''), 'Example Co.')) $failures[] = "{$page['source_path']} must not keep the shared footer inline.";
foreach ($plan['templates'] as $template) if (!str_contains((string) ($template['canonical_block_markup'] ?? ''), '"slug":"footer"')) $failures[] = "Template {$template['slug']} must reference the footer part.";
$bindings = array();
foreach ($plan['runtime_declarations'] as $declaration) {
    if ('forms' !== ($declaration['type'] ?? null)) continue;
    foreach ($declaration['payload']['entities'] ?? array() as $entity) foreach ($entity['bindings'] ?? array() as $binding) $bindings[] = (string) ($binding['source_path'] ?? '');
}
if (2 !== count($bindings) || array('wordpress-site-plan/shared/footer#footer') !== array_values(array_unique($bindings))) $failures[] = 'One form binding per device document must anchor on the shared part, got ' . json_encode($bindings) . '.';
foreach ($plan['diagnostics'] ?? array() as $diagnostic) if ('wordpress_site_plan_shell_retained_runtime_binding' === ($diagnostic['code'] ?? null)) $failures[] = 'No route may keep its footer for its form binding: ' . ($diagnostic['message'] ?? '');

if (array() !== $failures) throw new RuntimeException(implode("\n", array_unique($failures)));
echo "shared-footer-form-device-gated-hide-hoist: passed\n";
