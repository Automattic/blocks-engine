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

/** The colours the links render, as published and with a link colour chosen in Global Styles. */
$render = static function (string $css, string $body): array {
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => '<!doctype html><html><head><meta charset="utf-8"><title>Shop</title><style>body{color:#111}' . $css . '</style></head><body><main><h1>Shop</h1>' . $body . '</main></body></html>',
    )))->toArray();
    $plan = $result['source_reports']['wordpress_site_plan'];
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
        file_put_contents($file, '<!doctype html><style>body{color:#111}' . (null === $link ? '' : 'a:where(:not(.wp-element-button)){color:' . $link . '}') . '</style><style>' . $sheet . '</style>'
            . preg_replace('/<!--.*?-->/s', '', $result['serialized_blocks'])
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
foreach (array(
    'links that look like their text' => array('.rich a{color:inherit;text-decoration:underline}', $rich, array(TEXT), array(CHOSEN)),
    'a colour for links elsewhere' => array('.rich a{color:inherit}.sale,.badge:disabled .tag{color:#c80000}', $rich . '<p>See <a class="sale" href="/a">this</a> too.</p>', array(TEXT, $red), array(CHOSEN, $red)),
    'another colour the rule holds back' => array('.sale{color:#c80000}.rich a{color:inherit}', '<div class="rich"><p>Read <a class="sale" href="/menu">the menu</a> now.</p></div>', array(TEXT), array(TEXT)),
    'a colour for all links' => array('a{color:#c80000}.rich a{color:inherit}', $rich . '<p>See <a href="/a">this</a> too.</p>', array(TEXT, $red), array(TEXT, CHOSEN)),
    // The theme takes the colour most links have. Captured pages carry their own.
    'the colour most links have' => array('body{font:10px Arial}.copy{font:16px Georgia}.copy a{color:#c80000}.rich a{color:inherit}', '<div class="copy"><p>' . str_repeat('Our <a href="/a">seasonal offers</a> change with every week of the year. ', 4) . '</p></div><div class="rich"><p style="font:16px Georgia">Read <a href="/menu">the menu</a> now.</p></div>', array($red, $red, $red, $red, TEXT), array($red, $red, $red, $red, TEXT)),
) as $case => [$css, $body, $published, $chosen]) {
    $actual = $render($css, $body);
    if (array($published, $chosen) !== $actual) throw new RuntimeException("$case: expected " . json_encode(array($published, $chosen)) . ', got ' . json_encode($actual));
}
echo "inherited link colour follows Global Styles: ok\n";
