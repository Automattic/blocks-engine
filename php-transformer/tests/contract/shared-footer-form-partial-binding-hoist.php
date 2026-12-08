<?php
declare(strict_types=1);

/**
 * Three routes share a footer that holds a form. One route also loads a rule
 * that restyles every button, so its form entity is not the entry route's and
 * cannot move into the shared part. The routes whose form matches must still
 * share the footer part from their templates; the odd route keeps its footer,
 * form binding and all, in its own content and its template does not render
 * the shared part as well.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$page = static fn (string $title, string $style = ''): string => '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>' . $title . '</title><style>body{margin:0}header,footer{padding:20px;background:#333;color:#fff}' . $style . '</style></head><body>'
    . '<header><nav><a href="/">Home</a> <a href="/about/">About</a> <a href="/contact/">Contact</a></nav></header>'
    . '<main><h1>' . $title . '</h1><p>Body text for ' . $title . '.</p></main>'
    . '<footer><p>© 2026 Example Co.</p><form action="/subscribe" method="post"><label for="email">Email</label><input id="email" type="email" name="email"><button type="submit">Subscribe</button></form></footer>'
    . '</body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $page('Home'),
    'about/index.html' => $page('About'),
    'contact/index.html' => $page('Contact', 'button{font-family:Georgia,serif}'),
)))->toArray()['source_reports']['wordpress_site_plan'];

$failures = array();
$footers = array_values(array_filter($plan['template_parts'], static fn (array $part): bool => 'footer' === ($part['slug'] ?? null)));
if (1 !== count($footers) || 'shared_shell' !== ($footers[0]['placement']['kind'] ?? null)) $failures[] = 'The footer must be one shared_shell part.';
$footerPartMarkup = (string) ($footers[0]['canonical_block_markup'] ?? '');
if (!str_contains($footerPartMarkup, 'Example Co.')) $failures[] = 'The shared footer part must carry the footer copy.';
foreach ($plan['template_parts'] as $part) if ('inline_shared_shell' === ($part['placement']['kind'] ?? null)) $failures[] = "Part {$part['slug']} must not be placed inline in page content.";
$pages = array_column($plan['pages'], null, 'source_path');
$templates = array_column($plan['templates'], null, 'slug');
foreach (array('index.html' => 'front-page', 'about/index.html' => 'page') as $source => $templateSlug) {
    if (str_contains($pages[$source]['canonical_block_markup'] ?? 'Example Co.', 'Example Co.')) $failures[] = "{$source} must not keep the shared footer inline.";
    $templateSlug = isset($templates[$templateSlug]) ? $templateSlug : 'index';
    if (!str_contains($templates[$templateSlug]['canonical_block_markup'] ?? '', '"slug":"footer"')) $failures[] = "Template {$templateSlug} must reference the footer part.";
}
$contact = (string) ($pages['contact/index.html']['canonical_block_markup'] ?? '');
if (1 !== substr_count($contact, 'Example Co.') || !str_contains($contact, 'Subscribe')) $failures[] = 'contact/index.html must keep its own footer inline, once.';
$contactTemplates = array_filter($plan['templates'], static fn (array $template): bool => str_contains((string) $template['slug'], 'contact'));
if (1 !== count($contactTemplates)) $failures[] = 'contact/index.html must get its own override template.';
foreach ($contactTemplates as $template) if (str_contains($template['canonical_block_markup'], '"slug":"footer"')) $failures[] = "Template {$template['slug']} must not render the shared footer next to the route's inline footer.";
$bindings = array();
foreach ($plan['runtime_declarations'] as $declaration) {
    if ('forms' !== ($declaration['type'] ?? null)) continue;
    foreach ($declaration['payload']['entities'] ?? array() as $entity) foreach ($entity['bindings'] ?? array() as $binding) $bindings[] = (string) ($binding['source_path'] ?? '');
}
sort($bindings);
if (array('contact/index.html', 'wordpress-site-plan/shared/footer#footer') !== $bindings) $failures[] = 'One form binding must anchor on the shared part and one on contact/index.html, got ' . json_encode($bindings) . '.';

if (array() !== $failures) throw new RuntimeException(implode("\n", array_unique($failures)));
echo "shared-footer-form-partial-binding-hoist: passed\n";
