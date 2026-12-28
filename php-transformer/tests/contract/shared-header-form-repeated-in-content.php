<?php
declare(strict_types=1);

/**
 * The header holds a dialog with a form, and one route repeats that exact form
 * in its content. The repeats are bound at their own positions, so they do not
 * keep the header's form in the page: the header becomes one shared part with
 * the form bound in it, and each repeat stays bound where it is. A header form
 * that differs between routes is not shared.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$form = static fn (string $field): string => '<form action="/send" method="post"><label>Name <input type="text" name="name" required></label><label>Topic <input type="text" name="' . $field . '"></label><button type="submit">Send request</button></form>';
$page = static fn (string $title, string $headerForm, string $content): string => '<!doctype html><html lang="en"><head><title>' . $title . '</title><style>header{display:flex;gap:20px}form{display:grid;gap:12px}</style></head><body>'
    . '<header><a href="/">Example Co.</a><nav><a href="/">Home</a><a href="/about/">About</a></nav><dialog id="request"><h2>Request a visit</h2>' . $headerForm . '</dialog></header>'
    . '<main><h1>' . $title . '</h1><p>Welcome to the ' . $title . ' page.</p>' . $content . '</main></body></html>';
$compile = static fn (string $home, string $about): array => (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $home, 'about/index.html' => $about)))->toArray()['source_reports']['wordpress_site_plan'];

$failures = array();
$check = static function (bool $passed, string $message) use (&$failures): void {
    if (!$passed) $failures[] = $message;
};
/** Every form binding as `source path => count`, checking that each one names the block at its position. */
$bindings = static function (array $plan, string $case) use ($check): array {
    $markup = array_column(array_merge($plan['pages'], $plan['template_parts']), 'canonical_block_markup', 'source_path');
    $positions = array();
    foreach ($plan['runtime_declarations'] as $declaration) {
        if ('forms' !== ($declaration['type'] ?? null)) continue;
        foreach ($declaration['payload']['entities'] ?? array() as $entity) foreach ($entity['bindings'] ?? array() as $binding) {
            $source = $binding['source_path'];
            $check($binding['search_block_markup'] === substr($markup[$source] ?? '', $binding['position']['offset'], $binding['position']['length']), "{$case}: a binding on {$source} does not name the block at its position.");
            $positions[$source][$binding['position']['offset']] = true;
        }
    }
    $counts = array_map('count', $positions);
    ksort($counts);
    return $counts;
};
$headerParts = static fn (array $plan): array => array_values(array_filter($plan['template_parts'], static fn (array $part): bool => 'header' === ($part['area'] ?? null)));

$topic = $form('topic');
foreach (array('one repeat' => 1, 'two repeats' => 2) as $case => $repeats) {
    $repeated = '';
    for ($repeat = 1; $repeat <= $repeats; ++$repeat) $repeated .= '<section><h2>Section ' . $repeat . '</h2>' . $topic . '</section>';
    $plan = $compile($page('Home', $topic, $repeated), $page('About', $topic, ''));
    $headers = $headerParts($plan);
    $check(1 === count($headers) && 'shared_shell' === ($headers[0]['placement']['kind'] ?? null), "{$case}: the header must be one shared part.");
    $check(1 === substr_count($headers[0]['canonical_block_markup'] ?? '', '<form'), "{$case}: the shared header must hold its form.");
    foreach ($plan['pages'] as $row) $check(!str_contains($row['canonical_block_markup'], 'Request a visit'), "{$case}: {$row['source_path']} must not keep the header.");
    $expected = array('index.html' => $repeats, ($headers[0]['source_path'] ?? 'header') => 1);
    $actual = $bindings($plan, $case);
    $check($expected === $actual, "{$case}: expected bindings " . json_encode($expected) . ', got ' . json_encode($actual) . '.');
}

// The routes' header forms send different fields: each route keeps its own.
$plan = $compile($page('Home', $topic, '<section><h2>Section</h2>' . $topic . '</section>'), $page('About', $form('budget'), ''));
$check(array() === array_filter($headerParts($plan), static fn (array $part): bool => 'shared_shell' === ($part['placement']['kind'] ?? null) && array() === ($part['placement']['excluded_template_slugs'] ?? array())), 'different forms: one header must not serve both routes.');
foreach (array('index.html' => 'topic', 'about/index.html' => 'budget') as $source => $field) {
    $rows = array_values(array_filter($plan['pages'], static fn (array $row): bool => $source === $row['source_path']));
    $check(str_contains($rows[0]['canonical_block_markup'], 'Request a visit') && str_contains($rows[0]['canonical_block_markup'], 'name="' . $field . '"'), "different forms: {$source} must keep its own header form.");
}
$check(array('about/index.html' => 1, 'index.html' => 2) === $bindings($plan, 'different forms'), 'different forms: every form must stay bound on its page.');

if (array() !== $failures) throw new RuntimeException(implode("\n", array_unique($failures)));
echo "shared-header-form-repeated-in-content: passed\n";
