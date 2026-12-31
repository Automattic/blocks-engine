<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// Automattic/blocks-engine#10492: Core puts a menu link's classes on its list
// item and leads its address home, so `a:not(.btn)` reached the .btn link too, and `a.btn` reached none.
foreach (array(
    'class' => array('nav a:not(.btn)', 'btn'),
    'class, menu named by class' => array('.menu a:not(.btn)', 'btn'),
    'one link by class' => array('nav a.btn', 'btn', true),
    'address' => array('nav a:not([href="#call"])', 'route-href-[a-f0-9]+'),
) as $case => $row) {
    [$selector, $class] = $row;
    $asked = isset($row[2]) ? '\.' . $class : ':not\(\.' . $class . '\)';
    $html = '<!doctype html><html lang="en"><head><title>Menu</title><style>nav{display:flex;gap:30px}@media(max-width:780px){' . $selector . '{display:none}}</style></head><body><header><nav class="menu">'
        . '<a href="#one">Services</a><a href="#two">Areas</a><a class="btn" href="#call">Call</a></nav></header><main><p>Text</p></main></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
    $css = implode("\n", array_filter(array_column($result['assets'], 'content'), 'is_string'));
    preg_match_all('/[^{}]*(?:\.btn|\.route-href-|\[href)[^{}]*(?=\{display:none)/', $css, $rules);
    if (array() === $rules[0]) throw new RuntimeException($case . ': the rule must be carried.');
    foreach ($rules[0] as $rule) {
        foreach (explode(',', $rule) as $arm) {
            if (!preg_match('/\.wp-block-navigation-item\)?(?::not\(\.be-c-0\))*' . $asked . '/', $arm)) throw new RuntimeException($case . ': the rule must ask the menu item for the class, got ' . trim($arm));
        }
    }
}

// #10711: a later, equally specific rule must unhide the box the hide rule reached.
$frames = '';
foreach (array(
    'address' => array('nav a[href^="tel:"]{display:inline-flex}', false, 'Phone us, Book'),
    'class' => array('nav a.call{display:inline-flex}', false, 'Phone us, Book'),
    'list' => array('nav a[href^="tel:"]{display:inline-flex}', true, 'Phone us, Book'),
    'no show rule' => array('', false, 'Book'),
) as $case => [$show, $list, $mobile]) {
    $links = array('<a href="#food">Food</a>', '<a' . ('class' === $case ? ' class="call"' : '') . ' href="tel:+15555550100">Phone us</a>', '<a class="btn" href="#book">Book</a>');
    $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Shop</title><style>nav{display:flex;gap:16px}@media(max-width:600px){nav a:not(.btn){display:none}' . $show . '}</style></head><body><header><nav>'
        . ($list ? '<ul><li>' . implode('</li><li>', $links) . '</li></ul>' : implode('', $links)) . '</nav></header><main><h1>Shop</h1></main></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
    $plan = $result['source_reports']['wordpress_site_plan'];
    $css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? null) && 'editor' !== ($asset['stylesheet_target'] ?? null)), 'content'));
    // Render the Core boxes, using the classes and URLs the plan actually publishes.
    $header = implode('', array_column($plan['template_parts'], 'canonical_block_markup'));
    $menu = preg_replace_callback('/<!-- wp:navigation-link (\{.*?\}) \/-->/', static function (array $match): string {
        $link = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
        return '<li class="wp-block-navigation-item wp-block-navigation-link ' . htmlspecialchars($link['className'] ?? '') . '"><a class="wp-block-navigation-item__content" href="' . htmlspecialchars($link['url']) . '"><span class="wp-block-navigation-item__label">' . htmlspecialchars($link['label']) . '</span></a></li>';
    }, implode('', array_column($plan['menus'], 'block_markup')));
    $header = preg_replace_callback('/<!-- wp:navigation (\{.*?\}) \/-->/', static function (array $match) use ($menu): string {
        $nav = htmlspecialchars(json_decode($match[1], true, 512, JSON_THROW_ON_ERROR)['className']);
        return '<nav class="wp-block-navigation is-layout-flex ' . $nav . '"><ul class="wp-block-navigation__container ' . $nav . '">' . $menu . '</ul></nav>';
    }, $header);
    foreach (array(390 => $mobile, 1440 => 'Food, Phone us, Book') as $width => $expected) {
        $rendered = '<!doctype html><style>.wp-block-navigation .wp-block-navigation-item{display:flex}.wp-block-navigation .wp-block-navigation-item__content{display:block}</style><style>' . $css . '</style>' . $header;
        $frames .= '<iframe style="width:' . $width . 'px" data-case="' . $case . ' at ' . $width . 'px" data-expected="' . $expected . '" srcdoc="' . htmlspecialchars($rendered) . '"></iframe>';
    }
}
$file = HeadlessChrome::tempDirectory() . '/menu-links-' . bin2hex(random_bytes(6)) . '.html';
try {
    file_put_contents($file, '<!doctype html>' . $frames . '<script>addEventListener("load",()=>{for(const f of document.querySelectorAll("iframe")){f.dataset.visible=[...f.contentDocument.querySelectorAll("nav a")].filter(a=>a.getClientRects().length).map(a=>a.textContent.trim()).join(", ")}document.body.dataset.ready="yes"})</script>');
    $output = HeadlessChrome::domWhenPresent(HeadlessChrome::find(true), 'file://' . $file, 'body[data-ready]');
    preg_match_all('/data-case="([^"]+)" data-expected="([^"]+)"[^>]* data-visible="([^"]*)"/', $output, $rows, PREG_SET_ORDER);
    if (8 !== count($rows)) throw new RuntimeException('Expected four menu cases at two widths.');
    $failures = array();
    foreach ($rows as [, $case, $expected, $visible]) {
        if ($expected !== $visible) $failures[] = "$case: expected $expected, got $visible";
    }
    if (array() !== $failures) throw new RuntimeException(implode("\n", $failures));
} finally {
    unlink($file);
}

fwrite(STDOUT, "Menu link class rules passed\n");
