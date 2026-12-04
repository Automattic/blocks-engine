<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlCompilation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\NavigationToggleKind;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\NavigationToggleRecognizer;

// Keep file-backed navigation fixtures in the table without duplicating their markup.
$tests = dirname(__DIR__);
$fixtures = array();
foreach ( new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tests, FilesystemIterator::SKIP_DOTS)) as $file ) {
    $path = substr($file->getPathname(), strlen($tests) + 1);
    if ( ! str_contains($path, 'fixtures/') ) {
        continue;
    }
    if ( 'html' === $file->getExtension() ) {
        $fixtures[$path] = array((string) file_get_contents($file->getPathname()), '');
    } elseif ( 'json' === $file->getExtension() && ! str_ends_with($path, 'navigation-toggle-legacy-disagreements.json') ) {
        $data = json_decode((string) file_get_contents($file->getPathname()), true);
        $input = $data['input'] ?? array();
        foreach ( array( 'content', 'source_content', 'target_content' ) as $field ) {
            if ( is_string($input[$field] ?? null) && str_starts_with(ltrim($input[$field]), '<') ) {
                $key = 'content' === $field ? $path : $path . ':' . $field;
                $fixtures[$key] = array($input[$field], (string) ($input['options']['static_css'] ?? ''));
            }
        }
        $files = $input['artifact']['files'] ?? (str_starts_with($path, 'contract/fixtures/') ? ($data ?? array()) : array());
        $linkedCss = implode("\n", array_filter($files, static fn ($content, $name): bool => is_string($content) && str_ends_with($name, '.css'), ARRAY_FILTER_USE_BOTH));
        foreach ( $files as $name => $content ) {
            if ( is_string($content) && str_ends_with($name, '.html') ) {
                $fixtures[$path . ':' . $name] = array($content, $linkedCss);
            }
        }
    }
}
$fixtures = array_filter($fixtures, static fn (array $fixture, string $name): bool =>
    1 === preg_match('~(?:nav(?:igation)?|menu|hamburger|burger|drawer|toggle)~i', $name . ' ' . $fixture[0]), ARRAY_FILTER_USE_BOTH);
ksort($fixtures);

// Historical votes were recorded on the old implementations before they were
// removed. The snapshot lists only split votes, and names the callers that voted yes.
$legacy = json_decode((string) file_get_contents(__DIR__ . '/fixtures/navigation-toggle-legacy-disagreements.json'), true, 512, JSON_THROW_ON_ERROR);
foreach ( array_diff_key($legacy, $fixtures) as $name => $votes ) {
    throw new RuntimeException('Missing fixture: ' . $name);
}
// Only fixtures with recorded split votes carry assertions; compiling the
// others would only rebuild recognizer state that nothing checks.
foreach ( array_intersect_key($fixtures, $legacy) as $name => [$html, $css] ) {
    $votes = $legacy[$name];
    $compilation = new HtmlCompilation();
    $compilation->transform($html, array('static_css' => $css));
    $document = new DOMDocument();
    @$document->loadHTML('<?xml encoding="utf-8" ?>' . $html);
    $body = $document->getElementsByTagName('body')->item(0) ?? $document->documentElement;
    if ( ! $body instanceof DOMElement ) {
        throw new RuntimeException('Fixture has no document root: ' . $name);
    }
    $session = (new ReflectionProperty(HtmlCompilation::class, 'session'))->getValue($compilation);
    $preparer = (new ReflectionProperty(HtmlCompilation::class, 'authorSelectorSemanticPreparer'))->getValue($compilation);
    $preparer->prepare($html, $css, $body, array(), $session);
    $recognizer = (new ReflectionProperty(HtmlCompilation::class, 'navigationToggleRecognizer'))->getValue($compilation);
    foreach ( $document->getElementsByTagName('*') as $element ) {
        $path = $element->getNodePath();
        $result = $recognizer->recognize($element);
        if ( ! isset($votes[$path]) ) {
            continue;
        }
        if ( null === $result
            || (str_contains($votes[$path], 'converter') && ! $result->localChrome)
            || (str_contains($votes[$path], 'suppressor') && null === $result->opener) ) {
            throw new RuntimeException('Lost toggle evidence: ' . $name . ' ' . $path . ' (' . $votes[$path] . ')');
        }
        unset($votes[$path]);
    }
    if ( array() !== $votes ) {
        throw new RuntimeException('Missing historical toggle paths in ' . $name . ': ' . implode(', ', array_keys($votes)));
    }
}

// Pin kinds and rendered openers independently of the caller that uses them.
$cases = array(
    'bound checkbox' => array('<input id="control" type="checkbox"><label id="opener" for="control" aria-label="Menu"><span></span></label>', NavigationToggleKind::CheckboxLabel, 'opener'),
    'submenu checkbox' => array('<label><input id="control" type="checkbox">Products</label>', NavigationToggleKind::CheckboxLabel, null),
    'explicit navigation button' => array('<button id="control" aria-controls="panel">Browse</button><nav id="panel"></nav>', NavigationToggleKind::Button, 'control'),
    'native disclosure' => array('<details id="control"><summary id="opener" aria-label="Menu">☰</summary><nav></nav></details>', NavigationToggleKind::Disclosure, 'opener'),
    'glyph' => array('<button id="control">☰</button>', NavigationToggleKind::Glyph, 'control'),
    'stacked bars' => array('<button id="control"><span></span><span></span></button>', NavigationToggleKind::Glyph, 'control'),
    'form button' => array('<form><button id="control" title="Menu"></button></form>', null, null),
    'unrelated disclosure' => array('<button id="control" aria-label="Open search" aria-controls="search"></button><div id="search"></div>', NavigationToggleKind::Button, null),
    'ordinary CTA' => array('<a id="control" href="/menu">Read the menu</a>', null, null),
);
$recognizer = new NavigationToggleRecognizer();
foreach ( $cases as $name => [$html, $kind, $openerId] ) {
    $document = new DOMDocument();
    @$document->loadHTML('<?xml encoding="utf-8" ?><body>' . $html);
    $control = $document->getElementById('control') ?? throw new RuntimeException('Missing test control: ' . $name);
    $result = $recognizer->recognize($control);
    if ( $kind !== $result?->kind || $openerId !== $result?->opener?->getAttribute('id') ) {
        throw new RuntimeException('Unexpected toggle recognition: ' . $name);
    }
}
// A glyph-only landmark was already dropped by conversion. The source side
// must not count it and then pair the real menu's block with that empty shell.
$report = (new HtmlTransformer())->transform(
    '<nav aria-label="Menu opener"><button>☰</button></nav>'
    . '<nav aria-label="Primary"><a href="/a">A</a><a href="/b">B</a></nav>'
)->sourceReports['semantic_parity'];
if ( 'pass' !== $report['status']
    || 1 !== $report['landmarks']['source']['nav']
    || 1 !== $report['landmarks']['blocks']['nav']
    || array(2) !== array_column($report['navigation_menus']['source'], 'item_count')
    || array(2) !== array_column($report['navigation_menus']['blocks'], 'item_count') ) {
    throw new RuntimeException('Glyph-only chrome must not count as a source menu.');
}

echo "Navigation toggle recognition contract passed.\n";
