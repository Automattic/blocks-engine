<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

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
echo "authored-page-skips-whole-page-candidates: passed\n";
