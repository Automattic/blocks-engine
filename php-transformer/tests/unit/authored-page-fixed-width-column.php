<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Captured pages can center their text in a column no `max-width` describes.
// A new page takes that column, as a content size that fits narrow screens.
$cases = array(
    'a fixed width with automatic margins' => array('.text{width:900px;margin:0 auto}', '900px'),
    'a relative box in a one-track grid' => array('.strip{display:grid;grid-template-columns:100%}.text{position:relative;grid-area:1/1/2/2;justify-self:start;align-self:start;width:900px;margin:0 0 10px calc((100% - 980px) * 0.5);left:40px}', '900px'),
    'the only item of a flex row' => array('.strip{display:flex;width:980px;margin:0 auto}.text{--share:980;flex:var(--share) 1 0%;width:auto}', '980px'),
    // No column: the text fills the window, or its row places it unseen. A new
    // page then takes the plain layout, which names no captured width.
    'full width text' => array('.text{width:auto}', null),
    'a capped flex item' => array('.strip{display:flex;justify-content:center}.text{flex:1 1 0%;max-width:50%}', null),
);
foreach ($cases as $name => [$css, $expected]) {
    $files = array();
    foreach (array('index.html' => 'Home', 'about/index.html' => 'About', 'contact/index.html' => 'Contact') as $path => $title) {
        $files[$path] = '<html><head><title>' . $title . '</title><style>p,h1,body{margin:0}' . $css . '</style></head><body><header><nav><a href="/">Home</a><a href="/about/">About</a><a href="/contact/">Contact</a></nav></header>'
            . '<main><section class="strip"><div class="text"><h1>' . $title . ' us</h1><p>We have supplied tradespeople with durable workwear for twenty years.</p></div></section></main><footer><p>Footer</p></footer></body></html>';
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    $authored = array_column($plan['templates'], 'canonical_block_markup', 'slug')['authored-page'] ?? '';
    $actual = 1 === preg_match('/<!-- wp:post-content \{"layout":\{"type":"constrained","contentSize":"([^"]+)"\}\} \/-->/', $authored, $match) ? $match[1] : null;
    if ($expected !== $actual || (null === $expected && !str_contains($authored, '"layout":{"type":"constrained","contentSize":"720px"}} --><main'))) {
        fwrite(STDERR, "FAIL: {$name}: expected " . json_encode($expected) . ', got ' . json_encode($actual) . "\n{$authored}\n");
        exit(1);
    }
}
echo "authored-page-fixed-width-column: passed\n";
