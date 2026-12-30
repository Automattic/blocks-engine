<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeJsonProjection;

// A bare `a{color}` rule states the colour every unclassed link renders, so it
// is the link element default: theme.json states it as `elements.link` (`a` is
// not a theme.json element) and the theme stylesheet yields the matching
// declaration. Global Styles prints the link element as
// `a:where(:not(.wp-element-button))`, at the author rule's specificity and
// before the theme stylesheet, so a retained author declaration would win over
// every Global Styles link-colour edit.
$compile = static function (string $css): array {
    $plan = (new ArtifactCompiler())->compile(array(
        'entrypoint' => 'index.html',
        'files' => array(
            'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="style.css"></head><body><main><h1>Title</h1><p>Text <a href="/x">link</a></p><p class="note">Note <a href="/y">more</a></p></main></body></html>',
            'style.css' => $css,
        ),
    ))->sourceReports['wordpress_site_plan'];
    $theme = array();
    $css = '';
    foreach ($plan['writes'] as $write) {
        if ('theme.json' === $write['target_path']) $theme = json_decode($write['payload']['data'], true);
        if (str_ends_with($write['target_path'], '.css')) $css .= $write['payload']['data'];
    }
    $colors = array();
    (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $selector, string $body, array $ancestors) use (&$colors): void {
        foreach (CssRuleAnalyzer::declarationList($body) as $declaration) {
            if ('color' === $declaration['name']) $colors[trim($selector)][] = $declaration['value'];
        }
    });
    return array($theme, $colors);
};
$palette = static fn(array $theme): array => array_column($theme['settings']['color']['palette'] ?? array(), 'color', 'slug');

foreach (array(
    'inherit' => array('a{color:inherit;text-underline-offset:4px}', 'inherit'),
    'literal' => array('a{color:#772f3b;text-underline-offset:4px}', '#772f3b'),
) as $case => [$rule, $expected]) {
    [$theme, $colors] = $compile('body{margin:0;background:#faf8f2;color:#192b2b}' . $rule . '.note a:hover{color:#0a5c36}');
    if (isset($theme['styles']['elements']['a'])) throw new RuntimeException("$case: `a` is not a theme.json element; got styles.elements.a " . json_encode($theme['styles']['elements']['a']));
    $link = $theme['styles']['elements']['link']['color']['text'] ?? null;
    if (is_string($link) && 1 === preg_match('/^var:preset\|color\|([a-z0-9-]+)$/', $link, $slug)) $link = $palette($theme)[$slug[1]] ?? $link;
    if (!is_string($link) || strtolower($link) !== $expected) throw new RuntimeException("$case: the bare link rule's colour must be the link element default, got " . json_encode($theme['styles']['elements']['link'] ?? null));
    if (isset($colors['a'])) throw new RuntimeException("$case: the bare link colour must yield to Global Styles, kept a{color:" . implode(';', $colors['a']) . '}');
    if (!isset($colors['.note a:hover'])) throw new RuntimeException("$case: a scoped link state colour stays source-owned");
}

// A link colour that varies under a media query has no single element
// default, so the author rule keeps it.
[$theme, $colors] = $compile('body{margin:0;background:#faf8f2;color:#192b2b}a{color:#772f3b}@media (max-width:600px){a{color:#123456}}');
if (!isset($colors['a'])) throw new RuntimeException('A screen-conditional link colour must stay source-owned');

// `a:link` and `a:visited` stating one colour give every link that colour, as
// a bare `a` rule does, so they are the link element default too. A state arm
// also outranks rules a bare `a` does not: links such a rule selects keep it.
$pinned = static fn(array $colors, string $class): array => array_keys(array_filter($colors, static fn(string $selector): bool => 1 === preg_match('/^a:(?:link|visited)(?![^{]*' . preg_quote($class, '/') . ')/', $selector), ARRAY_FILTER_USE_KEY));
[$theme, $colors] = $compile('body{margin:0;background:#faf8f2;color:#192b2b}.note{color:#0a5c36}a:link{color:#772f3b;text-decoration:none}a:visited{color:#772f3b}a:hover{color:#0a5c36}');
$link = $theme['styles']['elements']['link']['color']['text'] ?? null;
if (is_string($link) && 1 === preg_match('/^var:preset\|color\|([a-z0-9-]+)$/', $link, $slug)) $link = $palette($theme)[$slug[1]] ?? $link;
if ('#772f3b' !== $link) throw new RuntimeException('states: one colour for :link and :visited is the link element default, got ' . json_encode($link));
if (isset($colors['a']) || array() !== $pinned($colors, '.note')) throw new RuntimeException('states: plain links must yield to Global Styles, kept ' . json_encode($colors));
if (array() === array_filter(array_keys($colors), static fn(string $selector): bool => str_starts_with($selector, 'a:link') && str_contains($selector, '.note'))) throw new RuntimeException('states: a link a weaker class rule selects keeps the state colour, got ' . json_encode($colors));
if (!isset($colors['a:hover'])) throw new RuntimeException('states: the hover colour stays source-owned');
foreach (array('one state' => 'a:link{color:#772f3b}', 'two colours' => 'a:link{color:#772f3b}a:visited{color:#123456}', 'another bare colour' => 'a{color:#123456}a:link,a:visited{color:#772f3b}') as $case => $rule) {
    [, $colors] = $compile('body{margin:0;background:#faf8f2;color:#192b2b}' . $rule);
    if (array() === $pinned($colors, '.wp-element-button')) throw new RuntimeException("states, $case: the state rule stays as authored, got " . json_encode($colors));
}

// The restated rule names the rules it keeps its colour for, a hover state and
// a box's own links among them. It styles links only, so the box around them
// keeps its text colour as a block setting.
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<!doctype html><link rel="stylesheet" href="style.css"><main><h1>Title</h1><p>Text <a href="/x">link</a></p></main><aside><div class="box"><h2>Links</h2><ul><li><a href="/y">More</a></li></ul></div></aside>',
    'style.css' => 'body{background:#eee;color:#574f47}a:link{color:#000}a:visited{color:#000}a:hover{color:#83776b}.box{color:#574f47;padding:4px}.box a:link{color:#000}',
)))->sourceReports['wordpress_site_plan'];
if (1 !== preg_match('/<!-- wp:group \{[^>]*"className":"box"[^>]*"textColor":/', stripslashes((string) json_encode($plan)))) throw new RuntimeException('states: a box around links keeps its text colour control');

// A link that becomes a button block on one route splits the bare rule into
// complementary route-gated arms (`:where(:root:is(.be-r-…)) a:not(…)` and
// `:where(:root:not(.be-r-…)) a`). Together they still state the link
// element default, and each arm yields its colour; the arm that reaches the
// button block's link keeps it.
$head = '<!doctype html><html><head><link rel="stylesheet" href="/style.css"></head><body><main>';
$plan = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array(
        'style.css' => 'body{margin:0;background:#faf8f2;color:#192b2b}a{color:inherit;text-underline-offset:4px}.button{display:inline-flex;align-items:center;background:#192b2b;color:white;min-height:48px;padding:12px 23px;text-decoration:none;border:1px solid #192b2b;font-size:14px}.button.secondary{background:transparent;color:#192b2b;border-color:#d9dcd2}',
        'index.html' => $head . '<h1>Home</h1><p>Text <a href="/x">link</a></p><div class="share"><a class="button secondary" href="https://example.com/share?u=1" target="_blank" rel="noopener">Share</a><a class="button secondary" href="https://example.com/post?u=1" target="_blank" rel="noopener">Post</a></div></main></body></html>',
        'about.html' => $head . '<h1>About</h1><p>Text <a href="/y">more</a></p></main></body></html>',
        'contact.html' => $head . '<h1>Contact</h1><p>Mail <a href="/z">us</a></p></main></body></html>',
    ),
))->sourceReports['wordpress_site_plan'];
$theme = array();
$css = '';
foreach ($plan['writes'] as $write) {
    if ('theme.json' === $write['target_path']) $theme = json_decode($write['payload']['data'], true);
    if (str_ends_with($write['target_path'], '.css')) $css .= $write['payload']['data'];
}
$gated = 0;
$linkColors = array();
(new CssStylesheetTransformer())->visitStyleRules($css, static function (string $selector, string $body) use (&$gated, &$linkColors): void {
    foreach (CssStylesheetTransformer::splitSelectorList($selector) ?? array() as $arm) {
        if (1 !== preg_match('/^:where\(:root[^)]*\)\)\s+(a(?::not\(:where\(\.blocks-engine-role-[a-z]+\)\))?|.*wp-block-button__link.*)$/', trim($arm), $match)) continue;
        ++$gated;
        foreach (CssRuleAnalyzer::declarationList($body) as $declaration) {
            if ('color' === $declaration['name']) $linkColors[str_starts_with($match[1], 'a') ? 'link' : 'button'][] = $declaration['value'];
        }
    }
});
if (0 === $gated) throw new RuntimeException('route-gated: the fixture must split the link rule into route-gated arms: ' . $css);
if ('inherit' !== ($theme['styles']['elements']['link']['color']['text'] ?? null)) throw new RuntimeException('route-gated: complementary gated link arms state the link element default, got ' . json_encode($theme['styles']['elements']['link'] ?? null));
if (isset($linkColors['link'])) throw new RuntimeException('route-gated: gated link arms must yield their colour, kept ' . implode(';', $linkColors['link']));
if (!isset($linkColors['button'])) throw new RuntimeException('route-gated: the arm reaching the button block link keeps its colour');

// Gated arms that do not reach every route style some routes only, which
// Global Styles cannot state: the colour stays source-owned.
$projected = static fn(string $css): array => (new ThemeJsonProjection())->project(array(array('kind' => 'css', 'source_path' => 'style.css', 'content' => $css)))['theme'];
$theme = $projected(':where(:root:is(.be-r-0a1b2c3d)) a{color:#772f3b}');
if (isset($theme['styles']['elements']['link']['color'])) throw new RuntimeException('A link colour gated to one route is not the link element default');
$theme = $projected(':where(:root:not(.be-r-0a1b2c3d,.be-r-1a2b3c4d)) a,:where(:root:is(.be-r-0a1b2c3d)) a{color:#772f3b}');
if (isset($theme['styles']['elements']['link']['color'])) throw new RuntimeException('Gated link arms that leave a route out are not the link element default');
$theme = $projected(':where(:root:not(.be-rs-0a1b2c3d)) a,:where(:root.be-rs-0a1b2c3d) a{color:#772f3b}');
if (!isset($theme['styles']['elements']['link']['color']['text'])) throw new RuntimeException('Complementary route-set gates reach every route');

// Most documents share one stylesheet with a bare link colour; standalone
// pages load only their own <style> with another one. The majority colour is
// the link element default, and each standalone page keeps its own: Global
// Styles prints `elements.link` as `a:where(:not(.wp-element-button))`
// (0,0,1), so the page's own link colour is raised to (0,0,2), still below
// the page's class rule on a link (`.button{color:white}`, 0,1,0). The
// majority and the raised documents are judged as for the body
// (DesignSystem::dominantRoot()).
$standaloneSite = static function (string $standaloneCss) use ($palette): array {
    $shared = static fn(string $title): string => '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/style.css"></head><body><main><h1>' . $title . '</h1><p>Text <a href="/x">link</a></p></main></body></html>';
    $standalone = static fn(string $title, string $css): string => '<!doctype html><html><head><title>' . $title . '</title><style>' . $css . '</style></head><body><main><h1>' . $title . '</h1><p>Read <a href="/y">more</a></p><p><a class="button" href="/doc.pdf">Download</a></p></main></body></html>';
    $plan = (new ArtifactCompiler())->compile(array(
        'entrypoint' => 'index.html',
        'files' => array(
            'style.css' => 'body{margin:0;background:#faf8f2;color:#192b2b}a{color:#772f3b;text-underline-offset:4px}@media print{a{color:black}}',
            'index.html' => $shared('Home'),
            'about/index.html' => $shared('About'),
            'contact/index.html' => $shared('Contact'),
            'notes/index.html' => $shared('Notes'),
            // Its missing parents become generated route pages, which have
            // no source rendering to preserve and do not veto the default.
            'library/guides/intro/index.html' => $shared('Intro'),
            'agents/index.html' => $standalone('Agents', $standaloneCss),
            'saisies/index.html' => $standalone('Saisies', 'body{margin:0;background:#f6f4ee;color:#202a36}a{color:#136893}.button{display:inline-block;background:#16344d;color:white;padding:12px 23px}'),
        ),
    ))->sourceReports['wordpress_site_plan'];
    $theme = array();
    $sheets = array();
    foreach ($plan['writes'] as $write) if ('theme.json' === $write['target_path']) $theme = json_decode($write['payload']['data'], true);
    foreach ($plan['assets'] ?? array() as $asset) {
        if ('css' !== ($asset['kind'] ?? null) || 'editor' === ($asset['stylesheet_target'] ?? 'both') || !is_string($asset['content'] ?? null)) continue;
        foreach ($asset['scopes'] ?? array() as $scope) $sheets[is_string($scope['source_path'] ?? null) ? $scope['source_path'] : '*'][] = $asset['content'];
    }
    // Screen colour declarations on link arms, per document stylesheet.
    $links = array();
    foreach ($sheets as $source => $contents) foreach ($contents as $css) {
        (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $selector, string $body, array $ancestors) use (&$links, $source): void {
            if (array() !== $ancestors) return;
            foreach (CssStylesheetTransformer::splitSelectorList($selector) ?? array() as $arm) {
                $arm = trim((string) preg_replace('/^:where\(:root[^\s]*\)\s+/', '', trim($arm)));
                if (1 !== preg_match('/^a(?::not\([^()]*(?:\([^()]*\))?[^()]*\))*$|^\.button$/', $arm)) continue;
                foreach (CssRuleAnalyzer::declarationList($body) as $declaration) if ('color' === $declaration['name']) $links[$source][] = array($arm, strtolower($declaration['value']));
            }
        });
    }
    $link = $theme['styles']['elements']['link']['color']['text'] ?? null;
    if (is_string($link) && 1 === preg_match('/^var:preset\|color\|([a-z0-9-]+)$/', $link, $slug)) $link = $palette($theme)[$slug[1]] ?? $link;
    return array(is_string($link) ? strtolower($link) : null, $links);
};
$standaloneLink = static function (array $links, string $source, string $hex): ?string {
    foreach ($links[$source] ?? array() as [$arm, $value]) if (str_starts_with($arm, 'a') && str_contains($value, $hex)) return $arm;
    return null;
};
[$link, $links] = $standaloneSite('body{margin:0;background:#f7f5ef;color:#142c3b}a{color:#174c65}.button{display:inline-block;background:#173b4b;color:white;padding:12px 20px}');
if ('#772f3b' !== $link) throw new RuntimeException('standalone: the majority bare link colour must be the link element default, got ' . json_encode($link));
foreach (array('index.html', 'about/index.html') as $source) {
    foreach ($links[$source] ?? array() as [$arm, $value]) if (str_contains($value, '772f3b')) throw new RuntimeException("standalone: $source must yield the majority link colour to Global Styles, kept $arm{color:$value}");
}
foreach (array('agents/index.html' => '174c65', 'saisies/index.html' => '136893') as $source => $hex) {
    $arm = $standaloneLink($links, $source, $hex);
    // (0,0,2): one type shim on the bare link arm, no class weight.
    if (null === $arm || 1 !== preg_match('/^a:not\(be-t-0\)$/', $arm)) throw new RuntimeException("standalone: $source must keep its own link colour raised above the link element rule, got " . json_encode($links[$source] ?? null));
    $button = array_values(array_filter($links[$source], static fn(array $entry): bool => '.button' === $entry[0]));
    if (array() === $button || !str_contains($button[0][1], 'white')) throw new RuntimeException("standalone: $source keeps its class link colour above the raised copy");
}

// A standalone page whose own `p a{color}` (0,0,2) beats its bare link
// colour today would lose to the raised copy: the link colour stays
// source-owned on every document.
[$link, $links] = $standaloneSite('body{margin:0;background:#f7f5ef;color:#142c3b}p a{color:#0a5c36}a{color:#174c65}.button{color:white}');
if (null !== $link) throw new RuntimeException('standalone outranked: a link colour the raised copy would newly outrank keeps the link element unprojected, got ' . json_encode($link));
if (null === $standaloneLink($links, 'index.html', '772f3b') && null === $standaloneLink($links, '*', '772f3b')) throw new RuntimeException('standalone outranked: the shared link colour stays source-owned');

fwrite(STDOUT, "Link element color passed\n");
