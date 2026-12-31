<?php
declare(strict_types=1);

// A stylesheet can say that links look like the text around them. They do until
// the owner picks a link colour in Global Styles, which then reaches them. The
// rule keeps its weight where it is what holds back another colour.

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

const TEXT = 'rgb(17, 17, 17)';
const CHOSEN = 'rgb(11, 128, 16)';

/**
 * The colours the home page's links render, as published and with a link
 * colour chosen in Global Styles.
 *
 * @param array<string,string> $others Bodies of the pages that share the home page's stylesheet, by path.
 */
$render = static function (string $css, string $body, array $others = array()): array {
    $files = array();
    foreach (array('index.html' => $body) + $others as $path => $content) {
        $files[$path] = '<!doctype html><html><head><meta charset="utf-8"><title>Shop</title>' . (array() === $others ? '<style>body{color:#111}' . $css . '</style>' : '<link rel="stylesheet" href="/site.css">') . '</head><body><main><h1>Shop</h1>' . $content . '</main></body></html>';
    }
    if (array() !== $others) $files['site.css'] = 'body{color:#111}' . $css;
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
    $plan = $result['source_reports']['wordpress_site_plan'];
    $page = array_column($plan['pages'], null, 'source_path')['index.html'];
    $theme = array();
    $sheet = '';
    foreach ($plan['writes'] as $write) {
        if ('theme.json' === $write['target_path']) $theme = json_decode($write['payload']['data'], true);
        if (str_ends_with($write['target_path'], '.css')) $sheet .= $write['payload']['data'];
    }
    $stated = $theme['styles']['elements']['link']['color']['text'] ?? null;
    $palette = array_column($theme['settings']['color']['palette'] ?? array(), 'color', 'slug');
    $stated = null === $stated ? null : ($palette[str_replace('var:preset|color|', '', $stated)] ?? $stated);
    $colors = array();
    foreach (array($stated, CHOSEN) as $link) {
        // What WordPress prints for the link element, before the theme's own CSS.
        $file = HeadlessChrome::tempDirectory() . '/links-' . bin2hex(random_bytes(6)) . '.html';
        file_put_contents($file, '<!doctype html><html class="' . ($page['document_metadata']['root_attributes']['class'] ?? '') . '"><style>body{color:#111}' . (null === $link ? '' : 'a:where(:not(.wp-element-button)){color:' . $link . '}') . '</style><style>' . $sheet . '</style>'
            . preg_replace('/<!--.*?-->/s', '', $page['canonical_block_markup'])
            . '<script>document.body.innerHTML="<pre id=measurement>"+[...document.querySelectorAll("a")].map(a=>getComputedStyle(a).color).join("|")+"</pre>"</script>');
        $dom = (string) HeadlessChrome::domWhenPresent(HeadlessChrome::find(true), 'file://' . $file, '#measurement');
        unlink($file);
        preg_match('~<pre id="measurement">(.*?)</pre>~', $dom, $match);
        $colors[] = explode('|', $match[1] ?? '');
    }
    return $colors;
};

$rich = '<div class="rich"><p>Read <a href="/menu">the menu</a> before you order.</p></div>';
$red = 'rgb(200, 0, 0)';
// Pages that hold the same class on a linked card need other rules from the
// shared stylesheet. A class on the document root says which pages take which.
$card = '<p>We bake bread.</p><div class="rich"><a class="card" href="/menu"><h2>Lunch</h2><p>Soup and bread for two.</p></a></div>';
$others = array('jobs/index.html' => $rich, 'about/index.html' => $card, 'team/index.html' => $card, 'news/index.html' => $card);
foreach (array(
    'links that look like their text' => array('.rich a{color:inherit;text-decoration:underline}', $rich, array(TEXT), array(CHOSEN)),
    'a colour for links elsewhere' => array('.rich a{color:inherit}.sale,.badge:disabled .tag{color:#c80000}', $rich . '<p>See <a class="sale" href="/a">this</a> too.</p>', array(TEXT, $red), array(CHOSEN, $red)),
    'another colour the rule holds back' => array('.sale{color:#c80000}.rich a{color:inherit}', '<div class="rich"><p>Read <a class="sale" href="/menu">the menu</a> now.</p></div>', array(TEXT), array(TEXT)),
    'a colour for all links' => array('a{color:#c80000}.rich a{color:inherit}', $rich . '<p>See <a href="/a">this</a> too.</p>', array(TEXT, $red), array(TEXT, CHOSEN)),
    // The theme takes the colour most links have. Captured pages carry their own.
    'the colour most links have' => array('body{font:10px Arial}.copy{font:16px Georgia}.copy a{color:#c80000}.rich a{color:inherit}', '<div class="copy"><p>' . str_repeat('Our <a href="/a">seasonal offers</a> change with every week of the year. ', 4) . '</p></div><div class="rich"><p style="font:16px Georgia">Read <a href="/menu">the menu</a> now.</p></div>', array($red, $red, $red, $red, TEXT), array($red, $red, $red, $red, TEXT)),
    'links on some pages of a shared stylesheet' => array('.card{display:block;padding:10px}.rich a{color:inherit;text-decoration:underline}', $rich, array(TEXT), array(CHOSEN), $others),
    'another colour on some pages of a shared stylesheet' => array('.sale{color:#c80000}.card{display:block;padding:10px}.rich a{color:inherit}', '<div class="rich"><p>Read <a class="sale" href="/menu">the menu</a> now.</p></div>', array(TEXT), array(TEXT), $others),
) as $case => $page) {
    [$css, $body, $published, $chosen] = $page;
    $actual = $render($css, $body, $page[4] ?? array());
    if (array($published, $chosen) !== $actual) throw new RuntimeException("$case: expected " . json_encode(array($published, $chosen)) . ', got ' . json_encode($actual));
}
echo "inherited link colour follows Global Styles: ok\n";
