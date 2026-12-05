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

fwrite(STDOUT, "Link element color passed\n");
