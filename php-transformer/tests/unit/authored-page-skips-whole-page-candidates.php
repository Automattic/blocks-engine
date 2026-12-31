<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// A store's product detail pages are captured as pages, but each is a
// whole-page candidate: a consumer materializes it as its product, not as a
// page beside the ones a new page joins. Their shared description column
// must not outvote the column the captured pages show, even when the
// detail pages outnumber them.
$style = '<style>p,h1{margin:0}.wrap{display:grid;grid-template-columns:minmax(0, 1fr)}.cell{grid-area:1/1/2/2;position:relative}.text{align-self:start;justify-self:start}.wide{width:80%;margin-left:10%}.narrow{width:40%;margin-left:12%}</style>';
$page = static fn(string $title, string $column, string $body, string $head = ''): string => '<html><head><title>' . $title . '</title>' . $style . $head . '</head><body><header><nav><a href="/">Home</a><a href="/privacy/">Privacy</a><a href="/terms/">Terms</a></nav></header><main><div class="wrap"><section class="cell"><div class="wrap"><div class="cell text ' . $column . '">' . $body . '</div></div></section></div></main><footer><p>Footer</p></footer></body></html>';
$purchase = '<form method="post"><input type="hidden" name="variant_id" value="1"><input type="number" name="quantity" value="1"><button type="submit">Add to cart</button></form>';
$files = array(
    'index.html' => $page('Home', 'wide', '<h1>Lab supplies</h1><p>Research materials supplied for laboratory use.</p>'),
    'privacy/index.html' => $page('Privacy', 'wide', '<h1>Privacy</h1><p>How we collect and use the information you share with us.</p>'),
    'terms/index.html' => $page('Terms', 'wide', '<h1>Terms</h1><p>The terms that apply when you use this site and our services.</p>'),
);
foreach (array('flask' => 'Flask', 'beaker' => 'Beaker', 'pipette' => 'Pipette') as $slug => $name) {
    $product = array('@context' => 'https://schema.org', '@type' => 'Product', 'name' => $name, 'sku' => $slug, 'url' => 'https://example.test/product/' . $slug, 'offers' => array('@type' => 'Offer', 'price' => '12.00'));
    $files['product/' . $slug . '/index.html'] = $page($name, 'narrow', '<h1>' . $name . '</h1><p>A ' . strtolower($name) . ' supplied for laboratory research use only.</p>' . $purchase, '<script type="application/ld+json">' . json_encode($product) . '</script>');
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$fail = static function (string $message) use ($templates): never { fwrite(STDERR, "FAIL: {$message}\n" . json_encode($templates, JSON_PRETTY_PRINT) . "\n"); exit(1); };
$claimed = array();
foreach ($plan['pages'] as $captured) if (!empty($captured['whole_page_candidates'])) $claimed[] = $captured['source_path'];
sort($claimed);
if (array('product/beaker/index.html', 'product/flask/index.html', 'product/pipette/index.html') !== $claimed) $fail('each product detail page is a whole-page candidate: ' . json_encode($claimed));
$authored = $templates['authored-page'] ?? $fail('new pages need their own template');
// The captured pages' column: 144px from the left and 1152px wide at 1440px
// (144px right). The detail pages' column would leave 691.2px on the right.
foreach (array(',144px)', 'margin-right:clamp(') as $needle) {
    if (!str_contains($authored, $needle)) $fail("new-page template lacks {$needle}");
}
if (str_contains($authored, '691.2px') || str_contains($authored, '172.8px')) $fail('new pages render in the product detail column');
// Producers can name a page which the plan cannot use as a whole-page hint.
// Compare each omission with the same import without that hint, including the
// duplicate case, where the first hint is still present in the control.
$artifact = array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<main><h1>Home</h1></main>',
    'catalog/item.html' => '<main><h1>Item</h1></main>',
    'note.html' => array('content' => '<main><h1>Note</h1></main>', 'metadata' => array('post_type' => 'post')),
));
$compile = static function (array $artifact, bool $staged = false): array {
    $compiler = new ArtifactCompiler();
    if (!$staged) return $compiler->compile($artifact)->toArray()['source_reports'];
    $shared = $compiler->prepareShared($artifact);
    $receipts = $compiler->compilePreparedPages($shared, $compiler->preparePages($artifact, $shared));
    return $compiler->compose($shared, $receipts)->toArray()['source_reports'];
};
$withRows = static function (array $rows) use ($artifact): array {
    $artifact['runtime_declarations'] = array(array(
        'kind' => 'entity_collection', 'type' => 'records', 'source_path' => 'data/records.json',
        'payload' => array('schema' => 'generic/records/v1', 'entities' => $rows),
    ));
    return $artifact;
};
$row = array('id' => 'record-1', 'source_path' => 'catalog/item.html', 'source_route' => '/catalog/item', 'whole_page_candidate' => 'blocks-engine/whole-page-candidate/v1');
$good = $withRows(array($row));
$goodPlan = $compile($good)['wordpress_site_plan'];
$warningCode = 'wordpress_site_plan_whole_page_candidate_omitted';
$warnings = static fn(array $plan): array => array_values(array_filter($plan['diagnostics'], static fn(array $finding): bool => $warningCode === $finding['code']));
if ($goodPlan !== $compile($good, true)['wordpress_site_plan'] || array() !== $warnings($goodPlan)
    || 'record-1' !== (array_column($goodPlan['pages'], null, 'source_path')['catalog/item.html']['whole_page_candidates'][0]['entity_id'] ?? null)) {
    throw new RuntimeException('A fitting hint stays attached, with byte-identical whole and staged plans.');
}
$cases = array(
    'route_mismatch' => array_replace($row, array('source_route' => '/')),
    'missing_page' => array_replace($row, array('source_path' => 'missing.html')),
    'synthetic_page' => array_replace($row, array('source_path' => 'wordpress-site-plan/routes/catalog.html', 'source_route' => '/catalog')),
    'non_page_post_type' => array_replace($row, array('source_path' => 'note.html', 'source_route' => '/note')),
    'invalid_entity_id' => array_diff_key($row, array('id' => true)),
    'duplicate_candidate' => array_replace($row, array('id' => 'record-2')),
);
$failures = array();
foreach ($cases as $reason => $rejected) {
    $rows = 'duplicate_candidate' === $reason ? array($row) : array();
    $input = $withRows(array_merge($rows, array($rejected)));
    $whole = $compile($input);
    $staged = $compile($input, true);
    if (!isset($whole['wordpress_site_plan'], $staged['wordpress_site_plan'])) {
        $failures[] = "{$reason}: omission must not stop the plan";
        continue;
    }
    $actual = $whole['wordpress_site_plan'];
    $findings = $warnings($actual);
    $finding = $findings[0] ?? array();
    if ($actual !== $staged['wordpress_site_plan'] || 1 !== count($findings)
        || 'warning' !== ($finding['severity'] ?? null) || $rejected['source_path'] !== ($finding['source_path'] ?? null)
        || ($rejected['id'] ?? null) !== ($finding['entity_id'] ?? null) || $reason !== ($finding['reason'] ?? null)) {
        $failures[] = "{$reason}: expected one identical warning in whole and staged plans";
    }
    unset($rejected['whole_page_candidate']);
    $control = $compile($withRows(array_merge($rows, array($rejected))))['wordpress_site_plan'];
    foreach (array('pages', 'routes', 'operations', 'templates') as $key) {
        if ($control[$key] !== $actual[$key]) $failures[] = "{$reason}: changed {$key}";
    }
    if ($actual['runtime_declarations'] !== $whole['compiled_site']['runtime_declarations']) $failures[] = "{$reason}: rewrote the producer declaration";
    if (!in_array($warningCode, $actual['reporting']['diagnostic_codes'], true) || 'success_with_warnings' !== $actual['quality']['status']
        || $actual['plan_identity'] !== WordPressSitePlan::planIdentity($actual)) $failures[] = "{$reason}: warning missing from reporting, quality, or identity";
}
if (array() !== $failures) throw new RuntimeException(implode("\n", $failures));
echo "authored-page-skips-whole-page-candidates: passed\n";
