<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A lone page whose header stands inside its opening section, on that
// section's background. The front page keeps it there. The other templates
// have no such section and take the header as a part. A header that stands on
// its own is a part on the front page too.
$templates = static function (string $body, string $css = '.hero{height:600px;background:#a9cfe4}.bar{display:flex;padding:20px}'): array {
    $html = '<!doctype html><html><head><title>One page</title><style>' . $css . '</style></head><body>' . $body . '<footer><p>Foot</p></footer></body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toWordPressSitePlanView()['wordpress_site_plan'];
    $writes = array_column($plan['writes'], 'payload', 'target_path');
    $page = array_column($plan['pages'], 'canonical_block_markup', 'source_path')['index.html'];

    return array($writes['templates/front-page.html']['data'], $writes['templates/page.html']['data'], $page, $writes);
};
$header = '<header class="bar"><a href="/">Shop</a><nav><a href="#a">About</a><a href="#b">Prices</a></nav></header>';
$part = '<!-- wp:template-part {"slug":"header"';
foreach (array(
    'inside the opening section' => array('<main><section class="hero">' . $header . '<h1>Hello</h1></section><section id="a"><p>About us</p></section></main>', true),
    'on its own' => array($header . '<main><section class="hero"><h1>Hello</h1></section><section id="a"><p>About us</p></section></main>', false),
) as $case => [$body, $inPage]) {
    [$front, $other, $page] = $templates($body);
    if ($inPage !== str_contains($page, '<header') || $inPage === str_contains($front, $part)) {
        throw new RuntimeException('A header ' . $case . ' must stand ' . ($inPage ? 'in the page' : 'in the front page template') . ': ' . $front . "\n" . $page);
    }
    if (!str_contains($other, $part)) throw new RuntimeException('Other templates need the header part with a header ' . $case . ': ' . $other);
}

// Content before the nested header prevents that frame from moving. The
// front page uses the part in place; generated templates can place it directly.
$nestedHeader = '<header><nav aria-label="Main"><a href="#a">About</a><a href="#b">Prices</a></nav></header>';
[$front, , $page, $writes] = $templates('<main><section class="hero"><div class="specials"><p>Fresh pastries</p></div>' . $nestedHeader . '<h1>Hello</h1></section><section id="a"><h2>About us</h2></section><section id="b"><h2>Prices</h2></section></main>', '');
foreach (array('page', 'single', '404') as $slug) {
    $markup = $writes['templates/' . $slug . '.html']['data'] ?? '';
    if (1 !== substr_count($markup, $part) || 1 !== substr_count($markup, '<!-- wp:template-part {"slug":"footer"') || str_contains($markup, 'Fresh pastries')) {
        throw new RuntimeException("The generated {$slug} template needs one header and footer without the front page content.");
    }
}
if (str_contains($front, $part) || 1 !== substr_count($page, $part) || !preg_match('~<main\b[^>]*>.*' . preg_quote($part, '~') . '~s', $page)) {
    throw new RuntimeException('The front page must still render the shared header in its authored position.');
}
echo "single page header in hero: passed\n";
