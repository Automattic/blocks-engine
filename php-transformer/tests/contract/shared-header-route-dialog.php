<?php
declare(strict_types=1);

/**
 * A closed modal dialog inside the header can differ between routes: one route
 * styles its contents otherwise, or its form asks for other fields. A modal opens in
 * the top layer, so its place in the header shows nothing. Each route keeps
 * its own dialog, with its form, in the page content, and the rest of the
 * header is one landmark in one shared part that every template references.
 *
 * A dialog that reads its place in the header (a selector through the header,
 * a font the header sets) stays there, and so does one every route shares.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$site = 'header{background:#fff;position:relative;z-index:2;border-bottom:1px solid #ccc}header .bar{display:flex;gap:20px;height:80px}dialog{width:480px;border:0;padding:38px}dialog h2{font-size:42px;margin-bottom:12px}form{display:grid;gap:12px}';
$form = static fn (string $field): string => '<form action="/send" method="post"><label>Name <input type="text" name="name" required></label><label>Topic <input type="text" name="' . $field . '"></label><button type="submit">Send request</button></form>';
$page = static fn (string $title, string $field, string $css, string $note, array $markup): string => '<!doctype html><html lang="en"><head><title>' . $title . '</title><style>' . $css . '</style></head><body>'
    . ($markup['before'] ?? '') . '<header class="site"><div class="bar"><a href="/">Example Co.</a><nav><a href="/">Home</a><a href="/about/">About</a></nav>'
    . '<button type="button" aria-controls="request" aria-haspopup="dialog">Request a visit</button></div>'
    . '<dialog id="request" aria-labelledby="request-title"><h2 id="request-title">Request details</h2><p' . $note . '>We answer within a day.</p>' . $form($field) . '</dialog></header>' . ($markup['between'] ?? '')
    . '<main><h1>' . $title . '</h1><p>Welcome to the ' . $title . ' page.</p></main>' . ($markup['footer'] ?? '<footer><p>Example Co. footer</p></footer>') . ($markup['after'] ?? '') . '</body></html>';
$compile = static function (array $case) use ($page, $site): array {
    $css = $site . ($case['css'] ?? '');
    $files = array('index.html' => $page('Home', 'topic', $css, '', $case), 'about/index.html' => $page('About', $case['field'] ?? 'topic', $css, $case['note'] ?? '', $case));
    return (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
};

$failures = array();
$check = static function (bool $passed, string $message) use (&$failures): void {
    if (!$passed) $failures[] = $message;
};
/** The source paths that bind a form, checking that each binding names the block at its position. */
$bound = static function (array $plan, string $case) use ($check): array {
    $markup = array_column(array_merge($plan['pages'], $plan['template_parts']), 'canonical_block_markup', 'source_path');
    $sources = array();
    foreach ($plan['runtime_declarations'] as $declaration) {
        if ('forms' !== ($declaration['type'] ?? null)) continue;
        foreach ($declaration['payload']['entities'] ?? array() as $entity) foreach ($entity['bindings'] ?? array() as $binding) {
            $check($binding['search_block_markup'] === substr($markup[$binding['source_path']] ?? '', $binding['position']['offset'], $binding['position']['length']), "{$case}: a binding on {$binding['source_path']} does not name the block at its position.");
            $sources[$binding['source_path']] = true;
        }
    }
    ksort($sources);
    return array_keys($sources);
};
$headers = static fn (array $plan): array => array_values(array_filter($plan['template_parts'], static fn (array $part): bool => 'header' === ($part['area'] ?? null)));
$holdsHeader = static fn (string $markup): bool => 1 === preg_match('/<header\b/', $markup);

$restyled = array('note' => ' style="color:#a01020"');
foreach (array(
    'restyled dialog' => $restyled,
    'other fields' => array('field' => 'budget'),
    'field state elsewhere' => $restyled + array('css' => 'main label:has(:checked){opacity:.5}nav a:hover{opacity:.5}'),
    'no footer' => $restyled + array('footer' => ''),
    'wrapped page' => $restyled + array('before' => '<div class="app">', 'after' => '</div>'),
) as $case => $options) {
    $plan = $compile($options);
    $parts = $headers($plan);
    $check(1 === count($parts), "{$case}: the header must be one shared part.");
    foreach ($plan['templates'] as $template) $check(str_contains($template['canonical_block_markup'], '"slug":"' . ($parts[0]['slug'] ?? '-') . '"'), "{$case}: the {$template['slug']} template must reference the header.");
    $check(1 === substr_count($parts[0]['canonical_block_markup'] ?? '', '<header') && !str_contains($parts[0]['canonical_block_markup'] ?? '', 'Request details'), "{$case}: the part must hold the header landmark without the dialog.");
    foreach ($plan['pages'] as $row) {
        $markup = $row['canonical_block_markup'];
        $check(!$holdsHeader($markup) && !str_contains($markup, 'wp:template-part'), "{$case}: {$row['source_path']} must not keep a header.");
        $check(1 === substr_count($markup, 'Request details') && strpos($markup, 'Welcome to') < strpos($markup, 'Request details'), "{$case}: {$row['source_path']} must hold its own dialog after its content.");
        $check(str_contains($markup, 'name="' . ('about/index.html' === $row['source_path'] ? $options['field'] ?? 'topic' : 'topic') . '"'), "{$case}: {$row['source_path']} must keep its own form fields.");
    }
    $check(array('about/index.html', 'index.html') === $bound($plan, $case), "{$case}: each route's form must stay bound on its page.");
}

// Nothing to separate: the dialog is part of the header every route shares.
$plan = $compile(array());
$check(1 === count($headers($plan)) && str_contains($headers($plan)[0]['canonical_block_markup'], 'Request details'), 'same dialog: the shared header must keep it.');

// These dialogs would not look the same outside the header.
foreach (array(
    'selector through the header' => 'header dialog p{letter-spacing:3px}',
    'inherited font' => 'header{font-family:Georgia,serif}',
    'sibling selector' => '.bar + dialog{outline:3px solid red}',
    'field state in the header' => 'header:has(:checked){opacity:.5}',
    'focus in the header' => 'header:focus-within{opacity:.5}',
    'state of the header' => 'header:has(dialog[open]) + main{opacity:.5}',
) as $case => $css) {
    foreach ($compile(array('field' => 'budget', 'css' => $css))['pages'] as $row) {
        $markup = $row['canonical_block_markup'];
        $check($holdsHeader($markup) && strpos($markup, 'Request details') < strpos($markup, '</header>'), "{$case}: {$row['source_path']} must keep the dialog in its header.");
    }
}

if (array() !== $failures) throw new RuntimeException(implode("\n", array_unique($failures)));
echo "shared-header-route-dialog: passed\n";
