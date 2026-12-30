<?php
declare(strict_types=1);

/**
 * Utility builders generate a stylesheet per route from the classes that
 * route uses, and escape characters in class names (`.gap-3\.5` names
 * `gap-3.5`). A route whose sheet also styles `gap-3.5` must not read that
 * rule as one of `gap-3`'s: the footer's `gap-3` means the same on every
 * route, so it keeps its name and every route shares one footer part.
 */

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$page = static function (string $title, string $css, string $body): string {
    return '<!doctype html><html><head><title>' . $title . '</title><style>.row{display:flex;align-items:center}.gap-3{gap:0.75rem}' . $css . '</style></head><body>'
        . '<header><nav><a href="/">Home</a> <a href="/about/">About</a> <a href="/contact/">Contact</a></nav></header>'
        . '<main><h1>' . $title . '</h1>' . $body . '</main>'
        . '<footer><div class="row gap-3"><p>Example Studio</p><p>Main Street 1</p></div></footer></body></html>';
};
$files = array(
    'index.html' => $page('Home', '', '<p>Home copy.</p>'),
    'about/index.html' => $page('About', '', '<p>About copy.</p>'),
    // Only this route uses a gap-3.5 row, so only its sheet has the rule.
    'contact/index.html' => $page('Contact', '.gap-3\.5{gap:0.875rem}', '<div class="row gap-3.5"><p>Call us.</p><p>Write to us.</p></div>'),
);

$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$footers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'footer' === ($part['area'] ?? null)));
$assert(1 === count($footers), 'One footer part serves every route: ' . json_encode(array_column($footers, 'slug')));
foreach ($plan['pages'] as $row) {
    $assert(!str_contains($row['canonical_block_markup'], 'Main Street 1'), 'Route content keeps no footer copy: ' . $row['source_path']);
}

echo "Route-aligned chrome class with an escaped sibling name: passed\n";
