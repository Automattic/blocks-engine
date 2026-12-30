<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticCssCascade;

$items = '';
foreach (array('One', 'Two', 'Three', 'Four', 'Five') as $label) {
    $items .= '<li class="tab"><a href="/' . strtolower($label) . '/">' . $label . '</a></li>';
}
// This capture-only class stays on route input but is stripped from the isolated shell.
$counterpart = 'data-blocks-engine-capture-responsive-counterpart-123456789abc';
$page = static fn (string $route, string $header): string => '<!doctype html><html><head><title>' . $route . '</title>'
    . '<link rel="stylesheet" href="/tabs.css"><link rel="stylesheet" href="/' . $route . '.css"></head><body>'
    . '<div class="frame data-blocks-engine-capture-mobile-document" data-blocks-engine-capture-device-document="mobile" data-blocks-engine-capture-document-scope="">'
    // The canonical shell member caught the header in a runtime state that
    // its resting peers did not. This changes presentation, not menu identity.
    . ('a' === $route ? '<header class="site-header ' . $header . ' entering" data-blocks-engine-capture-runtime-state-classes="entering">'
        : '<header class="site-header ' . $header . '">')
    . '<h1>Site</h1><nav><a class="nav-logo" href="/">Site logo</a>'
    . '<ul class="tabs be-fold-' . $header . ' ' . $counterpart . '">' . $items . '</ul></nav></header><main><h2>' . $route . '</h2></main></div></body></html>';
$device = ':where([data-blocks-engine-capture-device-document="mobile"]) ';
$firstFour = $device . 'li.tab:nth-child(-n+4){display:inline-block}';
$plan = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'class_namespace' => 'fixture',
    'files' => array(
        'a.html' => $page('a', 'standard'),
        'b.html' => $page('b', 'standard'),
        'index.html' => $page('c', 'alternate'),
        'tabs.css' => 'nav{display:flex;align-items:center;justify-content:space-between}.tabs{display:flex;gap:20px}'
            . '.be-fold-standard{outline-style:solid}.be-fold-alternate{outline-style:dotted}'
            . 'li{display:list-item}' . $device . 'li.tab:nth-child(5){display:inline-block}',
        // Only the route compiles see these responsive gaps and the first four
        // item overrides. The gap projection can be first to claim the instance.
        'a.css' => $firstFour . '@media(max-width:700px){.tabs{gap:8px}}',
        'b.css' => $firstFour . '@media(max-width:700px){.tabs{gap:9px}}',
        'c.css' => $firstFour,
    ),
))->toArray()['source_reports']['wordpress_site_plan'];

$failures = 0;
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) {
        ++$failures;
        fwrite(STDERR, "FAIL: $message\n");
    }
};
$headers = array_values(array_filter($plan['template_parts'], static fn (array $part): bool => 'header' === $part['area']));
$assert(2 === count($headers), 'The import has a shared header and a distinct header variant.');
$assert(3 === count($plan['pages']), 'All three routes are present.');
$writes = array_column($plan['writes'], 'payload', 'target_path');
$publishedInstances = array_filter($plan['published_class_names'] ?? array(), static fn (string $token): bool => str_starts_with($token, 'blocks-engine-navigation-instance-'), ARRAY_FILTER_USE_KEY);
$instances = array();
foreach ($plan['pages'] as $route) {
    $source = $route['source_path'];
    $parts = array_values(array_filter($headers, static fn (array $part): bool =>
        in_array($source, $part['placement']['source_paths'] ?? array(), true)
        && str_contains($route['canonical_block_markup'], '"slug":"' . $part['slug'] . '"')
    ));
    $part = $parts[0] ?? array();
    $expectedSources = 'index.html' === $source ? array('index.html') : array('a.html', 'b.html');
    $assert(1 === count($parts) && 'inline_shared_shell' === ($part['placement']['kind'] ?? '')
        && $expectedSources === ($part['placement']['source_paths'] ?? array()), "$source references its expected inline header part.");
    $partMarkup = $writes['parts/' . ($part['slug'] ?? '') . '.html']['data'] ?? '';
    preg_match('/<!-- wp:navigation (\{.*?\}) \/-->/', $partMarkup, $opening);
    $nav = json_decode($opening[1] ?? '{}', true);
    $classes = $nav['className'] ?? '';
    $carried = array_values(array_intersect(explode(' ', $classes), $publishedInstances));
    $assert(1 === count($carried), "$source renders one published navigation instance.");
    $instance = $carried[0] ?? '';
    // Each variant's carrier always accompanies its generated instance. It
    // should also carry the instance rules, not ship a second published hook.
    $carrier = 'index.html' === $source ? 'be-fold-alternate' : 'be-fold-standard';
    $assert('' !== $instance && $instance === ($plan['published_class_names'][$carrier] ?? null), "$source folds its instance into the stable carrier.");
    if ('' !== $instance && isset($part['slug'])) $instances[$part['slug']] = $instance;

    $css = $localCss = '';
    foreach ($plan['assets'] as $asset) {
        if ('css' !== $asset['kind']) continue;
        foreach ($asset['scopes'] ?? array() as $scope) {
            if ('global' !== $scope['kind'] && $source !== ($scope['source_path'] ?? null)) continue;
            $css .= "\n" . $asset['content'];
            if ('global' !== $scope['kind']) $localCss .= "\n" . $asset['content'];
            break;
        }
    }
    preg_match_all('/\.wp-block-navigation:where\(\.([\w-]+)\) \.wp-block-navigation-item\{display:list-item/', $css, $listBase);
    $assert(array() !== array_intersect(explode(' ', $classes), $listBase[1]), "$source loads the engine list-navigation base for its rendered navigation.");
    $arms = array();
    (new CssStylesheetTransformer())->transform($css, static function (string $prelude, string $body) use (&$arms, $instance): string {
        if ('' !== $instance && str_contains($body, 'display:inline-block')
            && preg_match('/\.' . preg_quote($instance, '/') . '(?![\w-])/', $prelude)) {
            foreach (array('-n+4', 'n+5') as $position) {
                if (str_contains($prelude, ':nth-child(' . $position . ')')) $arms[$position] = true;
            }
        }
        return $prelude;
    });
    $assert(isset($arms['-n+4'], $arms['n+5']), "$source loads both nth-child arms for its rendered navigation instance.");
    preg_match_all('/\.wp-block-navigation\.([\w-]+)\s+\.wp-block-navigation__container>\.wp-block-navigation-item:nth-child\(-n\+4\)/', $localCss, $localInstances);
    $assert(array($instance) === array_values(array_unique($localInstances[1])), "$source's route stylesheet scopes its first-four override only to the rendered instance.");
    if ('index.html' !== $source) {
        $gap = 'a.html' === $source ? '8px' : '9px';
        $assert(str_contains($localCss, '.wp-block-navigation.' . $instance . '{gap:' . $gap . '}'),
            "$source's responsive gap also targets the rendered instance.");
    }

    // Evaluate with the part's actual classes, the route's root class and the
    // device scope carried by the enclosing group in the emitted route.
    $metadata = $route['document_metadata'];
    $dom = HtmlSerialization::parseDocument('<html class="' . ($metadata['root_attributes']['class'] ?? '') . '"><body>'
        . '<div data-be-d="mobile"><nav class="wp-block-navigation ' . $classes . '"><ul class="wp-block-navigation__container">'
        . str_replace('class="tab"', 'class="wp-block-navigation-item tab"', $items) . '</ul></nav></div></body></html>');
    $cascade = new StaticCssCascade($dom, $css);
    foreach ($dom->getElementsByTagName('li') as $item) {
        $style = $cascade->resolve($item, array('display'), array());
        $assert('inline-block' === ($style['display'] ?? ''), "$source: the projected rule beats the list base for {$item->textContent}.");
    }
}
$assert(2 === count(array_unique($instances)), 'The alternate header keeps its own navigation instance.');
if ($failures) exit(1);
echo "Shared header navigation instance tests passed\n";
