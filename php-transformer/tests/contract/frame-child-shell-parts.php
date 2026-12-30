<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A shared header the source styles through its frame (`.frame > .masthead`)
// renders as that frame's child, without the template part's own elements.
$filters = array();
function add_filter($hook, $callback, ...$args): void { $GLOBALS['filters'][$hook][] = $callback; }
function add_action(...$args): void {}
function remove_action(...$args): void {}
function remove_filter(...$args): void {}

$render = static function (string $rule, string $tag): string {
    $files = array(array('path' => 'website/style.css', 'content' => '.masthead{padding:20px}' . $rule . '{background:#eee}'));
    foreach (array('index', 'about', 'visit') as $route) {
        $files[] = array('path' => "website/{$route}.html", 'content' => '<!doctype html><html><head><title>' . $route . '</title><link rel="stylesheet" href="style.css"></head><body><div class="frame">'
            . "<{$tag} class=\"masthead\"><p>Harbour Lights</p><nav><a href=\"about.html\">About</a><a href=\"visit.html\">Visit</a></nav></{$tag}>"
            . "<div class=\"body\"><main><h1>Page {$route}</h1><p>Words of {$route}.</p></main></div></div></body></html>");
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    $part = array_column($plan['template_parts'], null, 'slug')['header'] ?? throw new RuntimeException('The routes share a header part.');
    $GLOBALS['filters'] = array();
    eval(preg_replace('/^<\?php\s*/', '', array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data']));
    $rendered = '<div class="wp-block-template-part blocks-engine-shell-transport">' . trim((string) preg_replace('/<!--.*?-->/s', '', $part['canonical_block_markup'])) . '</div>';
    foreach ($GLOBALS['filters']['render_block_core/template-part'] ?? array() as $filter) {
        $rendered = $filter($rendered, array('attrs' => array('slug' => 'header', 'className' => 'blocks-engine-shell-transport', 'tagName' => 'div')));
    }
    return trim($rendered);
};

$own = '~^<(?:div|header)\b[^>]*\bmasthead\b[^>]*>~';
foreach (array(
    array('.frame>.masthead', 'header', true),
    array('.frame>.masthead', 'div', true),
    array('.masthead+.body', 'header', true),
    array('.frame>div:first-child', 'div', true),
    array('.frame .masthead', 'header', false),
    array('.masthead>p', 'header', false),
    array('.other>.masthead', 'header', false),
) as [$rule, $tag, $bare]) {
    $html = $render($rule, $tag);
    if ($bare !== (1 === preg_match($own, $html, $opening))) throw new RuntimeException("`{$rule}` on a {$tag}: " . substr($html, 0, 200));
    if ($bare && 'div' === $tag && !str_contains($opening[0], ' role="banner"')) throw new RuntimeException('The source box keeps the header landmark: ' . $opening[0]);
}

echo "frame-child-shell-parts: passed\n";
