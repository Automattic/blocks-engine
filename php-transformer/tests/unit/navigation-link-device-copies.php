<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// One <nav> ships a link twice, a mobile copy and a desktop copy, and media
// queries show exactly one per width. The menu must hold one
// core/navigation-link that looks like whichever copy the source shows.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$base = '.m{display:block;font-size:14px}.d{display:none;font-size:30px}@media (min-width:1024px){.m{display:none}.d{display:block}}';
$compile = static function (string $nav, string $css): array {
    $html = '<!doctype html><html><head><title>Home</title><style>' . $css . '</style></head><body><header><nav>' . $nav . '</nav></header><main><h1>Welcome</h1><p>Opening hours and directions.</p></main></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
    $markup = '';
    array_walk_recursive($result['source_reports']['wordpress_site_plan'], static function ($value, $key) use (&$markup): void {
        if ('block_markup' === $key && is_string($value) && str_contains($value, 'wp:navigation-link')) $markup .= $value;
    });
    preg_match_all('/<!-- wp:navigation-link (\{.*?\}) \/-->/', $markup, $matches);
    $links = array_map(static fn (string $json): array => json_decode($json, true), $matches[1]);
    $styles = array_filter($result['assets'], static fn (array $asset): bool => 'css' === $asset['kind'] && !str_contains($asset['path'], 'editor'));

    return array(
        'html' => $html,
        'links' => $links,
        'labels' => array_map(static fn (array $link): string => trim(strip_tags($link['label'])), $links),
        'css' => implode("\n", array_column($styles, 'content')),
        'markup' => $markup,
        'page' => $result['serialized_blocks'],
    );
};

$mobile = '<div class="m"><a href="/">Acme</a></div>';
$desktop = '<div class="d"><a href="/">Acme</a></div>';
$menu = '<ul><li><a href="/work">Work</a></li><li><a href="/about">About</a></li></ul>';
$spans = '<span aria-hidden="true" class="gauge">Acme</span>';
$heading = '<div><h3 class="name">Acme</h3>' . $spans . $spans . '</div>';
$folded = array(
    'wrapped' => array($mobile . $desktop, ''),
    'wrapped, desktop copy first' => array($desktop . $mobile, ''),
    'classes on the links' => array('<a class="m" href="/">Acme</a><a class="d" href="/">Acme</a>', ''),
    'classes on the links, desktop copy first' => array('<a class="d" href="/">Acme</a><a class="m" href="/">Acme</a>', ''),
    'different wrappers' => array('<div class="m"><div><div></div><div><a href="/">Acme</a></div><div></div></div></div><div class="d"><div><a href="/">Acme</a></div></div>', ''),
    'different wrappers, desktop copy first' => array('<div class="d"><div><a href="/">Acme</a></div></div><div class="m"><div><div></div><div><a href="/">Acme</a></div><div></div></div></div>', ''),
    'heading and measuring copies' => array('<div class="m"><div><div></div><div><a href="/">' . $heading . '</a></div><div></div></div></div><div class="d"><div><a href="/">' . $heading . '</a></div></div>', '.name{margin:0;font-size:inherit}.gauge{display:none;position:absolute}'),
    'heading styled per copy' => array('<div class="m"><a href="/"><h3>Acme</h3></a></div><div class="d"><a href="/"><h3>Acme</h3></a></div>', 'h3{margin:0}.m h3{font-size:14px}.d h3{font-size:30px}'),
    'copies hidden with important rules' => array('<a class="m only-m" href="/">Acme</a><a class="d only-d" href="/">Acme</a>', '@media (min-width:1024px){.only-m{display:none!important}}@media (max-width:1023px){.only-d{display:none!important}}'),
    'link styled per copy' => array($mobile . $desktop, '.m,.d{font-size:20px}.m a{font-size:14px}.d a{font-size:30px}'),
);
$documents = array();
foreach ($folded as $case => [$nav, $css]) {
    $compiled = $compile($nav, $base . $css);
    $assert(array('Acme') === $compiled['labels'], $case . ': one Acme link, found ' . json_encode($compiled['labels']) . ': ' . $compiled['markup']);
    $assert('/' === $compiled['links'][0]['url'], $case . ': the link keeps its destination');
    // The restated rules reach the delivered CSS, not only the class list.
    preg_match_all('/be-device-copy-[a-f0-9]{16}/', $compiled['markup'], $carriers);
    $assert(array() !== $carriers[0], $case . ': the kept link restates the dropped copy');
    foreach ($carriers[0] as $carrier) $assert(str_contains($compiled['css'], '.' . $carrier . ':not(#' . $carrier . '){'), $case . ': ' . $carrier . ' has a rule');
    $documents[$case] = $compiled;
}

// A menu after the copies keeps its items exactly.
$alone = $compile($menu, $base);
$compiled = $compile($mobile . $desktop . $menu, $base);
$assert(array('Acme', 'Work', 'About') === $compiled['labels'], 'Copies before a menu fold: ' . json_encode($compiled['labels']));
$item = static fn (array $link): array => array_intersect_key($link, array('label' => 1, 'url' => 1, 'kind' => 1, 'className' => 1));
$assert(array_map($item, $alone['links']) === array_map($item, array_slice($compiled['links'], 1)), 'The menu items are unchanged: ' . $compiled['markup']);

$overlap = '.m{display:block}.d{display:none}@media (min-width:768px){.d{display:block}}@media (min-width:1024px){.m{display:none}}';
$separate = array(
    'visible together everywhere' => array('<div><a href="/">Acme</a></div><div><a href="/">Acme</a></div>', $base, array('Acme', 'Acme')),
    'visible together at some widths' => array($mobile . $desktop, $overlap, array('Acme', 'Acme')),
    'different destination' => array($mobile . '<div class="d"><a href="/home">Acme</a></div>', $base, array('Acme', 'Acme')),
    'different label' => array($mobile . '<div class="d"><a href="/">Acme Studio</a></div>', $base, array('Acme', 'Acme Studio')),
    'another link between' => array($mobile . '<div><a href="/work">Work</a></div>' . $desktop, $base, array('Acme', 'Work', 'Acme')),
    'a hover style only one copy has' => array($mobile . $desktop, $base . '.d a:hover{color:red}', array('Acme', 'Acme')),
);
foreach ($separate as $case => [$nav, $css, $expected]) {
    $compiled = $compile($nav, $css);
    $assert($expected === $compiled['labels'], $case . ': links stay separate, found ' . json_encode($compiled['labels']));
}

// Text between the copies keeps both places in the reading order. Such a nav
// is not a menu, so its links are counted on the page.
$compiled = $compile($mobile . '<p>Open daily</p>' . $desktop, $base);
$assert(2 === preg_match_all('/<a\b[^>]*>Acme</', $compiled['page']) && !str_contains($compiled['page'], 'be-device-copy-'), 'Copies with text between them do not fold: ' . $compiled['page']);

// Whole menus repeated per device are not copies of one link: navigation
// already imports these as one menu.
$compiled = $compile('<div class="m">' . $menu . '</div><div class="d">' . $menu . '</div>', $base);
$assert(array('Work', 'About') === $compiled['labels'] && !str_contains($compiled['page'], 'be-device-copy-'), 'Repeated menus stay with navigation: ' . $compiled['page']);

// The kept link's box restates the dropped copy's font. No heading carries that
// class, so a display class the h1 shares with the box still yields the heading
// face to Global Styles. A folded heading does carry its class, and there the
// restated font competes, so the display class keeps its face.
$fontCss = $base . 'body{font-family:Arial,sans-serif}.face{font-family:Georgia,serif}';
$fontPage = static function (string $nav, string $main) use ($fontCss, $assert): array {
    $html = '<!doctype html><html><head><title>Home</title><style>' . $fontCss . '</style></head><body><header><nav>' . $nav . '</nav></header><main>' . $main . '<p>Opening hours and directions.</p></main></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
    $plan = $result['source_reports']['wordpress_site_plan'];
    $heading = null;
    foreach ($plan['writes'] as $write) {
        if ('theme.json' === $write['target_path']) $heading = json_decode($write['payload']['data'], true)['styles']['elements']['heading']['typography']['fontFamily'] ?? null;
    }
    $assert(null !== $heading, 'Global Styles sets the heading face');
    $css = implode("\n", array_column($plan['assets'], 'content'));
    $assert(1 === preg_match('/\.(be-device-copy-[a-f0-9]{16}):not\(#\1\)\{[^}]*font-family:/', $css), 'The fold restates a font: ' . $css);

    return array($css, $result['serialized_blocks']);
};
$yields = '/\.face:not\(:where\(h1[^{]*\{font-family:/';
[$css] = $fontPage('<div class="m"><div class="face"><div><a href="/">Acme</a></div></div></div><div class="d"><div><a href="/">Acme</a></div></div>' . $menu, '<h1 class="face">Welcome</h1>');
$assert(1 === preg_match($yields, $css), 'A restated link box leaves the heading face to Global Styles: ' . $css);
[$css, $page] = $fontPage($menu, '<div><div class="m"><h1 class="face">Welcome</h1></div><div class="d"><h1>Welcome</h1></div></div>');
$assert(1 === preg_match('/<h1 class="[^"]*be-device-copy-/', $page), 'The kept heading carries the restated font: ' . $page);
$assert(1 !== preg_match($yields, $css), 'A restated font on a heading still competes: ' . $css);

$chrome = HeadlessChrome::find();
if ('' === $chrome) {
    echo 'SKIP rendered checks: ' . HeadlessChrome::MISSING . "\n";
    exit(0);
}

// The visible Acme text has the source's size at a mobile and a desktop width.
$frames = '';
foreach ($documents as $case => $compiled) {
    $link = $compiled['links'][0];
    $anchor = $link['metadata']['blocksEngineNavigationAnchor'] ?? array();
    $open = $close = '';
    foreach ($anchor['boxes'] ?? array() as $box) {
        $open .= '<' . $box['tag'] . ' class="' . $box['marker'] . ' ' . $box['className'] . '" style="' . htmlspecialchars($box['style']) . '">';
        $close = '</' . $box['tag'] . '>' . $close;
    }
    preg_match('/<!-- wp:navigation (\{.*?\}) -->/', $compiled['page'], $navigation);
    $class = 'wp-block-navigation ' . (json_decode($navigation[1] ?? '{}', true)['className'] ?? '');
    $rendered = '<!doctype html><meta charset="utf-8"><style>a{color:inherit}' . $compiled['css'] . '</style><nav class="' . $class . '"><ul class="wp-block-navigation__container ' . $class . '">'
        . '<li class="wp-block-navigation-item wp-block-navigation-link ' . ($link['className'] ?? '') . '">' . $open
        . '<a class="wp-block-navigation-item__content ' . ($anchor['className'] ?? '') . '" style="' . htmlspecialchars($anchor['style'] ?? '') . '" href="/"><span class="wp-block-navigation-item__label">' . $link['label'] . '</span></a>'
        . $close . '</li></ul></nav>';
    foreach (array('source' => $compiled['html'], 'import' => $rendered) as $side => $document) {
        foreach (array(390, 1440) as $width) $frames .= '<iframe data-key="' . htmlspecialchars($case . '|' . $side . '|' . $width) . '" width="' . $width . '" height="300" srcdoc="' . htmlspecialchars($document) . '"></iframe>';
    }
}
$script = <<<'JS'
onload = () => {
    const sizes = {};
    for (const frame of document.querySelectorAll('iframe')) {
        const page = frame.contentDocument, shown = [];
        const texts = page.createTreeWalker(page.querySelector('nav'), 4);
        while (texts.nextNode()) {
            const range = page.createRange();
            range.selectNodeContents(texts.currentNode);
            if (!texts.currentNode.textContent.trim() || !range.getBoundingClientRect().width) continue;
            shown.push(frame.contentWindow.getComputedStyle(texts.currentNode.parentElement).fontSize);
        }
        sizes[frame.dataset.key] = shown;
    }
    document.body.innerHTML = '<pre id="sizes">' + JSON.stringify(sizes) + '</pre>';
};
JS;
$page = tempnam(HeadlessChrome::tempDirectory(), 'nav-copies-');
rename($page, $page .= '.html');
file_put_contents($page, '<!doctype html><meta charset="utf-8"><body>' . $frames . '<script>' . $script . '</script>');
try {
    $dom = (string) shell_exec(HeadlessChrome::command($chrome) . ' --window-size=1500,900 --virtual-time-budget=5000 --dump-dom ' . escapeshellarg('file://' . $page) . ' 2>/dev/null');
} finally {
    unlink($page);
}
$assert(1 === preg_match('/<pre id="sizes">(.*?)<\/pre>/s', $dom, $match), 'Chrome measures the pages');
$sizes = json_decode(html_entity_decode($match[1]), true);
foreach (array_keys($documents) as $case) {
    foreach (array(390 => '14px', 1440 => '30px') as $width => $size) {
        foreach (array('source', 'import') as $side) {
            $shown = $sizes[$case . '|' . $side . '|' . $width] ?? null;
            $assert(array($size) === $shown, $case . ': the ' . $side . ' shows one Acme at ' . $size . ' at ' . $width . 'px, found ' . json_encode($shown));
        }
    }
}

echo "Navigation link device copies passed\n";
