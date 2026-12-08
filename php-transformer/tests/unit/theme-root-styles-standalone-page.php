<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

// Most documents share one stylesheet that paints the body. A standalone page
// authoring its own body paint and font must not keep the shared body
// defaults out of Global Styles. WordPress prints root Global Styles as
// `:root :where(body){…}` (0,1,0), after the theme stylesheets, so the
// standalone page keeps rendering its own design only when its own body
// declarations outrank that rule.
$shared = static fn(string $title, string $body = '<body>'): string => '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/style.css"></head>' . $body . '<main><h1>' . $title . '</h1><p>Text <a href="/x">link</a></p></main></body></html>';
$compile = static function (array $files): array {
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->sourceReports['wordpress_site_plan'];
    $theme = array();
    foreach ($plan['writes'] as $write) {
        if ('theme.json' === $write['target_path']) $theme = json_decode($write['payload']['data'], true);
    }
    // Frontend stylesheets each document loads, keyed by source path.
    $sheets = array();
    foreach ($plan['assets'] ?? array() as $asset) {
        if ('css' !== ($asset['kind'] ?? null) || 'editor' === ($asset['stylesheet_target'] ?? 'both') || !is_string($asset['content'] ?? null)) continue;
        foreach ($asset['scopes'] ?? array() as $scope) {
            if ('global' === ($scope['kind'] ?? null)) $sheets['*'][] = $asset['content'];
            elseif (is_string($scope['source_path'] ?? null)) $sheets[$scope['source_path']][] = $asset['content'];
        }
    }
    return array($theme, $sheets);
};
// Specificity (ids, classes, types) of a simple selector, :where() weightless.
$specificity = static function (string $selector): array {
    $selector = (string) preg_replace('/:where\((?:[^()]++|\((?:[^()]++)*\))*\)/', '', $selector);
    $selector = (string) preg_replace_callback('/:not\(((?:[^()]++)*)\)/', static fn(array $m): string => ' ' . $m[1], $selector);
    return array(
        preg_match_all('/#[\w-]+/', $selector),
        preg_match_all('/\.[\w-]+|\[[^\]]*\]|(?<!:):(?!not\b)[\w-]+/', $selector),
        preg_match_all('/(?:^|[\s>+~(])[a-z][\w-]*/i', $selector),
    );
};
// The body declarations a document's stylesheets carry for the given
// properties, each with its selector's specificity.
$bodyDeclarations = static function (array $sheets, array $properties) use ($specificity): array {
    $found = array();
    foreach ($sheets as $css) {
        (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $prelude, string $body, array $ancestors) use (&$found, $properties, $specificity): void {
            if (array() !== $ancestors) return;
            foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude) as $selector) {
                $selector = trim($selector);
                if (1 !== preg_match('/^(?::root\s+)?body(?![\w-])(?!\.editor-styles-wrapper)/', $selector)) continue;
                foreach (CssRuleAnalyzer::declarationList($body) as $declaration) {
                    if (in_array($declaration['name'], $properties, true)) $found[] = array('property' => $declaration['name'], 'value' => strtolower($declaration['value']), 'specificity' => $specificity($selector), 'selector' => $selector);
                }
            }
        });
    }
    return $found;
};
$files = array(
    'style.css' => ':root{--paper:#faf8f2;--ink:#192b2b}body{margin:0;background:var(--paper);color:var(--ink);font-family:Arial,sans-serif;font-size:17px;line-height:1.65}',
    'index.html' => $shared('Home'),
    'about/index.html' => $shared('About'),
    'notes/index.html' => $shared('Notes'),
);

[$theme] = $compile($files);
if (!isset($theme['styles']['color']['background'], $theme['styles']['color']['text'], $theme['styles']['typography']['fontFamily'])) throw new RuntimeException('shared body defaults need Global Styles on a uniform site');
$uniform = $theme['styles'];

$landing = 'landing/index.html';
$standalone = '<!doctype html><html><head><title>Landing</title><style>body{margin:0;background:#f6f4ee;color:#202a36;font:18px/1.7 Georgia,serif}</style></head><body><main><h1>Landing</h1><p>Own design</p></main></body></html>';
[$theme, $sheets] = $compile($files + array($landing => $standalone));
foreach (array('background', 'text') as $key) {
    if (($theme['styles']['color'][$key] ?? null) !== $uniform['color'][$key]) throw new RuntimeException("body $key needs the shared Global Styles default despite one standalone page authoring its own body paint: " . json_encode($theme['styles'] ?? null));
}
if (($theme['styles']['typography']['fontFamily'] ?? null) !== $uniform['typography']['fontFamily']) throw new RuntimeException('body font family needs the shared Global Styles default despite one standalone page authoring its own body font: ' . json_encode($theme['styles'] ?? null));

// The shared pages render through Global Styles: their stylesheet no longer
// pins the body paint or font.
$sharedPaint = $bodyDeclarations(array_merge($sheets['*'] ?? array(), $sheets['index.html'] ?? array()), array('background', 'background-color', 'color', 'font-family'));
if (array() !== $sharedPaint) throw new RuntimeException('shared body paint and font must yield to Global Styles: ' . json_encode($sharedPaint));

// The standalone page keeps its own paint and font, above `:root :where(body)`.
$own = $bodyDeclarations($sheets[$landing] ?? array(), array('background', 'background-color', 'color', 'font', 'font-family'));
foreach (array('#f6f4ee' => array('background', 'background-color'), '#202a36' => array('color'), 'georgia' => array('font', 'font-family')) as $needle => $properties) {
    $winning = array_filter($own, static fn(array $row): bool => in_array($row['property'], $properties, true) && str_contains($row['value'], $needle) && $row['specificity'] > array(0, 1, 0));
    if (array() === $winning) throw new RuntimeException("the standalone page must keep its own body $needle above the Global Styles body rule: " . json_encode($own));
}
// Raising is route-scoped: no stylesheet the shared pages load carries it.
foreach (array('index.html', 'about/index.html', 'notes/index.html') as $page) {
    foreach ($sheets[$page] ?? array() as $css) {
        if (str_contains(strtolower($css), '#f6f4ee') || str_contains(strtolower($css), 'georgia')) throw new RuntimeException("$page must not load the standalone page's body design");
    }
}

// A page that authors nothing renders the user-agent body, which a site
// default would repaint, so it still keeps the root default out.
[$theme] = $compile($files + array('bare/index.html' => '<!doctype html><html><head><title>Bare</title></head><body><main><h1>Bare</h1><p>Plain</p></main></body></html>'));
if (isset($theme['styles']['color']['background']) || isset($theme['styles']['color']['text'])) throw new RuntimeException('a page relying on user-agent body paint must keep the root colours out of Global Styles');

// A dissenting page whose body paint comes from a stylesheet the majority
// also loads cannot raise it without repainting the majority.
$scoped = $files;
$scoped['style.css'] = 'body{margin:0;background:white;color:black}.scope{background-color:#f0f0f0;color:#0b1621}';
foreach (array('index.html', 'about/index.html', 'notes/index.html') as $page) $scoped[$page] = $shared(basename(dirname('/' . $page)), '<body class="scope">');
$scoped['plain/index.html'] = $shared('Plain');
[$theme] = $compile($scoped);
$palette = array_column($theme['settings']['color']['palette'] ?? array(), 'color', 'slug');
$preset = static fn(?string $value): ?string => null === $value ? null : ($palette[str_replace('var:preset|color|', '', $value)] ?? $value);
if (isset($theme['styles']['color']['background']) || '#0b1621' === $preset($theme['styles']['color']['text'] ?? null)) throw new RuntimeException('a page painted by a body rule the majority shares must keep the majority root colours out of Global Styles: ' . json_encode($theme['styles'] ?? null));

// A standalone page whose own class rule on <body> outranks its body rule
// renders that class value; raising the body rule would invert them.
$classed = '<!doctype html><html><head><title>Classed</title><style>body{margin:0;background:#f6f4ee;color:#202a36;font-family:Georgia,serif}.theme{background-color:#101820}</style></head><body class="theme"><main><h1>Classed</h1><p>Own design</p></main></body></html>';
[$theme] = $compile($files + array('classed/index.html' => $classed));
if (isset($theme['styles']['color']['background'])) throw new RuntimeException('a page painted by its own body class must keep the root background out of Global Styles');
if (($theme['styles']['color']['text'] ?? null) !== $uniform['color']['text']) throw new RuntimeException('a class rule that only sets the background must not keep the body text colour out of Global Styles');

fwrite(STDOUT, "Root styles with a standalone page passed\n");
