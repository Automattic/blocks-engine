<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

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
    return array($theme, $sheets, $plan);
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

// A page that authors no styles renders the browser's defaults. It has no say
// in the site's defaults, and must not be repainted by them: its route alone
// reverts every root, link and heading value the theme states, in rules that
// outrank the Global Styles rule stating it.
$bare = 'bare/index.html';
$markup = static fn(string $head, string $body = '<body>', string $extra = ''): string => '<!doctype html><html><head><title>Bare</title>' . $head . '</head>' . $body . '<main><h1>Bare</h1><h2>Plain</h2><p>Plain <a href="/">link</a></p>' . $extra . '</main></body></html>';
$designed = $files;
$designed['style.css'] .= 'h1,h2,h3,h4,h5,h6{color:#102040;font-family:Georgia,serif;font-weight:500;letter-spacing:.5px}a{color:#0a5a5a}';
foreach (array('index.html', 'about/index.html', 'notes/index.html') as $page) $designed[$page] = str_replace('</main>', '<h2>Section</h2></main>', $designed[$page]);
[$expected] = $compile($designed);
[$theme, $sheets] = $compile($designed + array($bare => $markup('')));
if ($theme['styles'] !== $expected['styles']) throw new RuntimeException('a page that authors no styles must not change the site defaults: ' . json_encode(array($theme['styles'], $expected['styles'])));
$reverted = array();
foreach ($sheets[$bare] ?? array() as $css) {
    (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $prelude, string $body, array $ancestors) use (&$reverted, $specificity): void {
        if (array() !== $ancestors) return;
        foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector) {
            if (1 !== preg_match('/^(body|a|h[1-6])(?![\w-])/', trim($selector), $subject)) continue;
            foreach (CssRuleAnalyzer::declarationList($body) as $declaration) {
                if ('revert' === $declaration['value'] && $specificity($selector) > ('body' === $subject[1] ? array(0, 1, 0) : array(0, 0, 1))) $reverted[$subject[1]][$declaration['name']] = true;
            }
        }
    });
}
$properties = array('color.text' => 'color', 'color.background' => 'background-color', 'typography.fontFamily' => 'font-family', 'typography.fontSize' => 'font-size', 'typography.lineHeight' => 'line-height', 'typography.fontWeight' => 'font-weight', 'typography.letterSpacing' => 'letter-spacing', 'typography.textTransform' => 'text-transform', 'typography.fontStyle' => 'font-style');
$nodes = array('body' => array($theme['styles']), 'a' => array($theme['styles']['elements']['link'] ?? array()));
foreach (array('h1', 'h2', 'h3', 'h4', 'h5', 'h6') as $level) $nodes[$level] = array($theme['styles']['elements']['heading'] ?? array(), $theme['styles']['elements'][$level] ?? array());
$stated = 0;
foreach ($nodes as $subject => $styles) foreach ($styles as $style) foreach ($properties as $path => $property) {
    [$group, $key] = explode('.', $path);
    // `inherit` restates what the browser does without the rule.
    if (!isset($style[$group][$key]) || 'inherit' === $style[$group][$key]) continue;
    ++$stated;
    if (!isset($reverted[$subject][$property])) throw new RuntimeException("the page that authors no styles must keep the browser's $subject $property: " . json_encode($reverted));
}
if ($stated < 12 || !isset($theme['styles']['elements']['h2']['typography']['letterSpacing'])) throw new RuntimeException('the site must state root, link and heading defaults here: ' . json_encode($theme['styles']));
foreach (array_diff_key($sheets, array($bare => true)) as $page => $contents) foreach ($contents as $css) {
    if (1 === preg_match('/(?:^|[},])body[^{}]*\{[^}]*:revert/', $css)) throw new RuntimeException("$page must not load the browser defaults of the page that authors no styles");
}

// Defaults that restate the browser's own values repaint nothing: the page
// loads no stylesheet for them, and keeps following a Global Styles edit.
[$theme, $sheets] = $compile(array('index.html' => str_replace('</head>', '<link rel="stylesheet" href="/plain.css"></head>', $markup('')), $bare => $markup(''), 'plain.css' => 'body{color:#000;background:#fff}main{max-width:40rem}'));
if (str_contains(implode("\n", $sheets[$bare] ?? array()), ':revert')) throw new RuntimeException('a default that repaints nothing must not be reverted: ' . json_encode(array($theme['styles'], $sheets[$bare])));

// The styled pages still yield their body colour to Global Styles, including
// the overridden one in a sheet whose loading documents are not recorded: it
// would otherwise resurface there, as the browser's black for the page that
// authors no styles is not a colour that sheet renders.
$layered = $designed;
$layered['style.css'] = '@import "reset.css";' . $layered['style.css'];
$layered['reset.css'] = 'body{color:#212529;margin:0}';
foreach (array('without' => $layered, 'with' => $layered + array($bare => $markup(''))) as $case => $site) {
    [$theme, $sheets] = $compile($site);
    if (!isset($theme['styles']['color']['text'])) throw new RuntimeException("the site text colour must be published $case an unstyled page");
    foreach (array_diff_key($sheets, array($bare => true)) as $page => $contents) if (1 === preg_match('/(?:^|[},])body\{[^}]*(?<![\w-])color:#212529/', implode("\n", $contents))) throw new RuntimeException("$page must yield the reset's body colour $case an unstyled page");
}

// Any style the page authors, or a stylesheet the capture could not read, may
// decide what it renders without a `body` rule to raise. Such a page still
// keeps the root colours out of Global Styles.
foreach (array(
    'an inline style' => $markup('', '<body>', '<p style="color:red">Red</p>'),
    'an inline body style' => $markup('', '<body style="margin:0">'),
    'a style element' => $markup('<style>p{margin:0}</style>'),
    'a body colour attribute' => $markup('', '<body bgcolor="#eeeeee">'),
    'a stylesheet missing from the capture' => $markup('<link rel="stylesheet" href="/missing.css">'),
    'a remote stylesheet' => $markup('<link rel="stylesheet" href="https://cdn.example.com/site.css">'),
) as $case => $html) {
    [$theme] = $compile($files + array($bare => $html));
    if (isset($theme['styles']['color']['background']) || isset($theme['styles']['color']['text'])) throw new RuntimeException("a page with $case and no body paint of its own must keep the root colours out of Global Styles");
}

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

// A base on body that no text shows (each element states its own family and
// size) is not the site's text. Text the source never wrote follows
// theme.json, so that states what readers see; captured pages keep the base.
$based = static fn(string $title): string => '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/style.css"></head><body><header><h1 class="brand">Workshop</h1></header><footer><h1 class="brand">Workshop</h1></footer><main><h1 class="title">' . $title . '</h1><p class="copy">Text that every page of this site sets in its own size. <a class="more" href="/x">A text link</a></p></main></body></html>';
$css = 'body{margin:0;font-family:Arial,sans-serif;font-size:10px}.brand{font-family:Verdana,sans-serif;font-size:30px}.title{font-family:Verdana,sans-serif;font-size:56px}.copy{font-family:Georgia,serif;font-size:16px;line-height:1.5}.more{color:#7a2e1d}';
$based = array('index.html' => $based('Home'), 'about/index.html' => $based('About'), 'notes/index.html' => $based('Notes'));
[$theme, $sheets, $plan] = $compile(array('style.css' => $css) + $based);
$settings = $theme['settings'] ?? array();
$presets = array_column($settings['typography']['fontFamilies'] ?? array(), 'fontFamily', 'slug') + array_column($settings['typography']['fontSizes'] ?? array(), 'size', 'slug') + array_column($settings['color']['palette'] ?? array(), 'color', 'slug');
$literal = static fn(?string $value): ?string => null === $value ? null : ($presets[substr((string) strrchr('|' . $value, '|'), 1)] ?? $value);
$styles = $theme['styles'] ?? array();
$stated = array($styles['typography']['fontFamily'] ?? null, $styles['typography']['fontSize'] ?? null, $styles['typography']['lineHeight'] ?? null, $styles['elements']['heading']['typography']['fontFamily'] ?? $styles['elements']['h1']['typography']['fontFamily'] ?? null, $styles['elements']['h1']['typography']['fontSize'] ?? null, $styles['elements']['link']['color']['text'] ?? null);
$stated = array_map($literal, $stated);
if (array('Georgia,serif', '16px', '1.5', 'Verdana,sans-serif', '56px', '#7a2e1d') !== array_map(static fn(?string $value): ?string => null === $value ? null : str_replace(', ', ',', $value), $stated)) throw new RuntimeException('an unseen body base must yield to the prevailing text: ' . json_encode($stated));
foreach (array_keys($based) as $source) {
    $sizes = array_filter($bodyDeclarations($sheets[$source] ?? array(), array('font-size')), static fn(array $row): bool => $row['specificity'] >= array(0, 1, 1));
    if (array() === $sizes) throw new RuntimeException("$source must keep the source's base above Global Styles");
}
// A source without a family on body leaves the browser's, which no text here
// shows either. Large text in plain paragraphs is display text, not the size
// to read at, however much of it the pages hold.
$slogan = '<p class="slogan">' . str_repeat('A large slogan set in a plain paragraph. ', 8) . '</p></main>';
[$display, $displaySheets] = $compile(array('style.css' => str_replace('font-family:Arial,sans-serif;', '', $css) . '.slogan{font-family:Verdana,sans-serif;font-size:64px;line-height:54px}') + array_map(static fn(string $html): string => str_replace('</main>', $slogan, $html), $based));
$typography = $display['styles']['typography'] ?? array();
$presets = array_column($display['settings']['typography']['fontFamilies'] ?? array(), 'fontFamily', 'slug') + array_column($display['settings']['typography']['fontSizes'] ?? array(), 'size', 'slug');
$stated = array_map(static fn(string $key): string => str_replace(', ', ',', (string) ($presets[substr((string) strrchr('|' . ($typography[$key] ?? ''), '|'), 1)] ?? $typography[$key] ?? '')), array('fontFamily', 'fontSize', 'lineHeight'));
if (array('Georgia,serif', '16px', '1.5') !== $stated) throw new RuntimeException('new text must read as the text of the pages, not their slogans or the browser font: ' . json_encode($stated));
foreach (array_keys($based) as $source) if (!in_array('initial', array_column($bodyDeclarations($displaySheets[$source] ?? array(), array('font-family')), 'value'), true)) throw new RuntimeException("$source must keep the browser's font on its body");
// A paragraph an owner adds to a captured page reads the theme's text, and
// no captured one does. A captured one without a class is known by the block
// that holds it; when that has no class either it looks like the owner's, so
// that page leaves its paragraphs, and only those, on the base.
$addedText = static function (array $plan, string $source): array {
    $css = implode('', array_column(array_filter($plan['assets'], static fn(array $asset): bool => str_starts_with(basename($asset['target_path']), 'engine-support-source-text-') && in_array($source, array_column($asset['scopes'], 'source_path'), true)), 'content'));
    if (1 !== preg_match('/:where\((\.wp-block-[^()]*)\):where\(:not\(([^()]*)\)\)\{([^}]*)\}/', $css, $rule)) throw new RuntimeException("$source needs the theme's text on added blocks: $css");
    $markup = array_column($plan['pages'], 'canonical_block_markup', 'source_path')[$source];
    preg_match_all('/<!-- wp:paragraph (?:\{.*?"className":"([^"]*)".*?\} )?-->/', $markup, $paragraphs);
    $taken = array_filter($paragraphs[1], static fn(string $classes): bool => array() === array_intersect(explode(' ', $classes), explode(',', str_replace('.', '', $rule[2]))));
    return array(in_array('.wp-block-paragraph', explode(',', $rule[1]), true), in_array('.wp-block-list', explode(',', $rule[1]), true), count($paragraphs[1]), count($taken), $rule[3], $rule[2]);
};
[$paragraph, $list, $count, $taken, $text] = $addedText($plan, 'index.html');
if (!$paragraph || !$list || 0 === $count || 0 !== $taken || !str_contains($text, 'font-family:var(--wp--preset--font-family--') || !str_contains($text, 'line-height:1.5')) throw new RuntimeException('only added text reads the theme: ' . json_encode(array($paragraph, $list, $count, $taken, $text)));
[, , $plan2] = $compile(array('style.css' => $css) + array('notes/index.html' => str_replace('</main>', '<p>Bare</p></main>', $based['notes/index.html'])) + $based);
foreach (array('index.html' => true, 'notes/index.html' => false) as $source => $expected) {
    [$paragraph, $list, , $taken] = $addedText($plan2, $source);
    if ($expected !== $paragraph || !$list || ($paragraph && 0 !== $taken)) throw new RuntimeException("$source must tell added text from captured text: " . json_encode(array($paragraph, $list, $taken)));
}
[, , $held] = $compile(array('style.css' => $css . '.label{padding:9px}') + array('notes/index.html' => str_replace('</main>', '<div class="label"><p>Bare</p><p>Label</p></div></main>', $based['notes/index.html'])) + $based);
[$paragraph, , , , , $skipped] = $addedText($held, 'notes/index.html');
if (!$paragraph || !in_array('.label>*', explode(',', $skipped), true)) throw new RuntimeException("a classless paragraph in a classed block must not keep added ones on the base: $skipped");
// Copy left beside a post's dynamic date is captured text too.
$dated = $based;
foreach (array('one' => '05', 'two' => '06') as $slug => $day) $dated["$slug/index.html"] = strtr($based['notes/index.html'], array(
    'Notes' => "Story $slug", '</head>' => '<meta property="article:published_time" content="2023-02-' . $day . 'T05:15:00+00:00"></head>', '<main>' => '<main><article>', '</main>' => '</article></main>',
    '<p class="copy">' => '<div class="byline"><span class="small">Posted on <a href="/' . $slug . '/" rel="bookmark"><time datetime="2023-02-' . $day . 'T05:15:00+00:00">February ' . $day . ', 2023</time></a></span></div><p class="copy">Body ' . $slug . '. ',
));
[, , $plan3] = $compile(array('style.css' => $css . '.small{font-size:12px}') + $dated);
$byline = implode('', array_column(array_merge($plan3['templates'], $plan3['pages'], $plan3['template_parts']), 'canonical_block_markup'));
if (!str_contains($byline, 'wp:post-date') || 0 === preg_match_all('/<p(?: class="([^"]*)")?>(?=(?:<[^>]*>)*Posted on)/', $byline, $copies)) throw new RuntimeException('the byline must split around its date: ' . $byline);
$sheets = array_filter($plan3['assets'], static fn(array $asset): bool => str_starts_with(basename($asset['target_path']), 'engine-support-source-text-') && str_contains($asset['content'], '.wp-block-paragraph'));
if (array() === $sheets) throw new RuntimeException('added paragraphs beside a byline still read the theme');
foreach ($sheets as $sheet) foreach ($copies[1] as $classes) {
    preg_match('/\):where\(:not\(([^()]*)\)\)/', $sheet['content'], $rule);
    if (array() === array_intersect(explode(' ', $classes), explode(',', str_replace('.', '', $rule[1])))) throw new RuntimeException("the copy beside a post's date must not read as added text: [$classes] $rule[1]");
}
// The captured body's own wrapper restates the base inside generated
// templates; it lets go of it there, and only there.
$release = array_values(array_filter($plan['assets'], static fn(array $asset): bool => str_starts_with(basename($asset['target_path']), 'engine-support-source-text-') && str_contains((string) $asset['content'], '[data-be-d]')));
$bootstrap = array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data'];
if (1 !== count($release) || 1 !== preg_match('/if \( .*! \( .*is_front_page\(\).*' . preg_quote(basename($release[0]['target_path']), '/') . '/', $bootstrap)) throw new RuntimeException('the body wrapper must follow Global Styles on every route without a captured document');
// Where the base equals presets, the sheets read the theme's own and keep the
// family: a read nothing defines computes to the inherited value instead.
$noted = array_map(static fn(string $html): string => str_replace('</main>', '<p class="note">Small</p></main>', $html), $based);
[$theme, , $plan] = $compile(array('style.css' => $css . '.note{font-size:10px}') + $noted);
$defined = array();
foreach (array('font-size' => 'fontSizes', 'font-family' => 'fontFamilies') as $kind => $group) foreach ($theme['settings']['typography'][$group] ?? array() as $preset) $defined[] = "--wp--preset--$kind--" . $preset['slug'];
foreach ($plan['assets'] as $asset) {
    if (!str_starts_with(basename($asset['target_path']), 'engine-support-source-text-')) continue;
    preg_match_all('/var\((--[\w-]+)/', $asset['content'], $reads);
    if (array() === $reads[1] || array() !== array_diff($reads[1], $defined) || 1 !== preg_match('/^(?:body|\.wp-block-template-part)[^{]*\{[^}]*font-family:/', $asset['content'])) throw new RuntimeException('the source base must read presets the theme defines and state its family: ' . $asset['content']);
}
// That base is for chrome beside the content. The editor loads it on captured
// pages too, where a part inside a captured block keeps that block's text.
$chrome = HeadlessChrome::find();
if ('' !== $chrome) {
    $base = implode('', array_column(array_filter($plan['assets'], static fn(array $asset): bool => str_starts_with(basename($asset['target_path']), 'engine-support-source-text-') && str_starts_with($asset['content'], '.wp-block-template-part')), 'content'));
    foreach ($theme['settings']['typography']['fontFamilies'] as $preset) $base .= ":root{--wp--preset--font-family--{$preset['slug']}:{$preset['fontFamily']}}";
    $part = static fn(string $id): string => "<div class=\"wp-block-template-part\"><p id=\"$id\">Text</p></div>";
    $file = HeadlessChrome::tempDirectory() . '/template-part-text-' . bin2hex(random_bytes(6)) . '.html';
    file_put_contents($file, "<!doctype html><style>$base</style><body style=\"font-family:Georgia\"><div class=\"wp-site-blocks\">" . $part('header') . '<div>' . $part('framed')
        . '<aside style="font-family:Courier">' . $part('aside') . '</aside><main style="font-family:Courier">' . $part('content') . '</main></div></div>'
        . '<script>document.body.dataset.fonts=[...document.querySelectorAll("p")].map((p)=>p.id+":"+getComputedStyle(p).fontFamily.split(",")[0]).join(" ")</script>');
    try {
        $dom = (string) shell_exec(HeadlessChrome::command($chrome) . ' --dump-dom ' . escapeshellarg('file://' . $file) . ' 2>/dev/null');
    } finally {
        unlink($file);
    }
    preg_match('/data-fonts="([^"]*)"/', $dom, $fonts);
    if ('header:Arial framed:Arial aside:Courier content:Courier' !== ($fonts[1] ?? null)) throw new RuntimeException('only template parts beside the content take the source base: ' . ($fonts[1] ?? 'not measured'));
}
// Once the owner changes a value in Global Styles, the captured base lets go
// of that value alone, on captured documents and in the chrome of the others.
// A second link colour keeps the first out of the source's own link default,
// and a hover font keeps the base family stated.
[$theme, , $plan] = $compile(array('style.css' => $css . '.less{color:#1d2e7a}.more:hover{font-family:Verdana,sans-serif}') + array_map(static fn(string $html): string => str_replace('</p>', ' <a class="less" href="/y">More</a></p>', $html), $based));
$bootstrap = array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data'];
$owner = $registered = $filters = array();
function add_action(string $hook, callable $callback, int $priority = 10): void { global $filters; $filters[$hook] = $callback; }
function wp_get_global_styles(array $path = array(), array $context = array()): array { global $theme, $owner; return 'base' === ($context['origin'] ?? '') ? $theme['styles'] : array_replace_recursive($theme['styles'], $owner); }
function _wp_array_get(array $value, array $path): mixed { foreach ($path as $key) $value = $value[$key] ?? null; return $value; }
function wp_style_is(string $handle): bool { global $registered; return isset($registered[$handle]); }
function wp_styles(): object { global $registered; return (object) array('registered' => $registered); }
function get_theme_file_path(string $path): string { global $plan; return 'data:text/css;base64,' . base64_encode(array_column($plan['assets'], 'content', 'target_path')[$path]); }
function wp_add_inline_style(string $handle, string $css): void { global $registered; $registered[$handle]->inline = $css; }
if (1 !== preg_match("/^add_action\( 'enqueue_block_assets', static function \(\): void \{\n    \\\$theme = .*?^\}, 20 \);$/ms", $bootstrap, $runtime)) throw new RuntimeException('the theme must let captured text follow the values the owner changes');
eval($runtime[0]);
preg_match_all("/wp_enqueue_style\( '([^']+)', get_theme_file_uri\( '[^']*engine-support-source-text-/", $bootstrap, $handles);
if (2 !== count($handles[1])) throw new RuntimeException('captured documents and the other routes each load one base sheet');
// A page served in a captured document's context (a store's cart) is not that
// document: its own text follows the theme, as on any page the site adds.
$view = array();
function is_page(): bool { return true; }
function is_front_page(): bool { return false; }
function get_queried_object_id(): int { global $view; return $view['queried']; }
function get_theme_file_uri(string $path): string { return $path; }
function wp_enqueue_style(string $handle, string $path): void { global $view; $view['loaded'][] = $path; }
preg_match_all('/^    \$blocks_engine_page_scope = .*$|^    if \( .*engine-support-source-text-.*$/m', $bootstrap, $selection);
preg_match('/\'([a-f0-9]{64})\'=>/', implode($selection[0]), $identity);
foreach (array('captured page' => array(9, 9, $identity[1], 'body:not('), 'page in its context' => array(5, 9, $identity[1], '.wp-block-template-part'), 'added page' => array(5, 5, '', '.wp-block-template-part')) as $name => list($queried, $blocks_engine_page_id, $blocks_engine_page_identity, $base)) {
    $view = array('queried' => $queried, 'loaded' => array());
    $blocks_engine_page_uri = '' === $blocks_engine_page_identity ? 'added' : null;
    eval(implode("\n", $selection[0]));
    if (1 !== count($view['loaded']) || !str_starts_with(array_column($plan['assets'], 'content', 'target_path')[$view['loaded'][0]], $base)) throw new RuntimeException("$name must load the one base its own text follows: " . json_encode($view['loaded']));
}
$changes = array(
    'font-family' => array('typography' => array('fontFamily' => 'monospace')),
    'font-size' => array('typography' => array('fontSize' => '21px')),
    'line-height' => array('typography' => array('lineHeight' => '2')),
    'color' => array('elements' => array('link' => array('color' => array('text' => '#bada55')))),
);
foreach (array('' => array()) + $changes as $changed => $owner) foreach (array('', 'blocks-engine-editor-') as $prefix) {
    $registered = array();
    foreach ($handles[1] as $handle) $registered[$prefix . $handle] = (object) array('src' => 'sheet.css', 'inline' => null);
    // The editor collects its canvas styles in a second pass.
    $filters['enqueue_block_assets']();
    $filters['enqueue_block_assets']();
    foreach ($registered as $sheet) {
        if ('' === $changed) {
            if ('sheet.css' !== $sheet->src || null !== $sheet->inline) throw new RuntimeException('untouched Global Styles must leave the captured base alone');
            continue;
        }
        foreach (array_keys($changes) as $property) {
            $kept = 1 === preg_match('/[{;]' . $property . ':(?!inherit)/', (string) $sheet->inline);
            if (false !== $sheet->src || $kept === ($property === $changed)) throw new RuntimeException("changing $changed must release that value alone, not $property: " . $sheet->inline);
        }
        if (str_contains($sheet->inline, '[data-be-d]') && 'color' !== $changed && !str_contains($sheet->inline, $changed . ':inherit')) throw new RuntimeException("the body wrapper must keep following $changed");
    }
}
// The base most text renders stays the theme's default.
[$theme] = $compile(array('style.css' => str_replace('font-family:Georgia,serif;font-size:16px;', '', $css)) + $based);
$sizes = array_column($theme['settings']['typography']['fontSizes'] ?? array(), 'size', 'slug');
$size = (string) ($theme['styles']['typography']['fontSize'] ?? '');
if ('10px' !== ($sizes[substr((string) strrchr('|' . $size, '|'), 1)] ?? $size)) throw new RuntimeException('a visible body base stays the default: ' . json_encode($theme['styles']['typography'] ?? null));

fwrite(STDOUT, "Root styles with a standalone page passed\n");
