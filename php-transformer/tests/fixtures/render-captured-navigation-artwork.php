<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\NavigationOpenerRuntime;

function add_filter(string $hook, callable $callback, int $priority, int $arguments): void
{
    $GLOBALS['openerFilters'][] = $callback;
}

function wp_kses(string $html, array $allowed): string
{
    return strip_tags($html, array_keys($allowed));
}

$cases = array();
// Header excerpts from the two real captures. The HTML keeps their capture
// attributes verbatim; the CSS is trimmed to the header and uses local fonts.
foreach (array(15, 19) as $capture) {
    $source = (string) file_get_contents(__DIR__ . '/captured-navigation-artwork-' . $capture . '.html');
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(array('path' => 'index.html', 'content' => $source))))->toWordPressSitePlanView()['wordpress_site_plan'];
    // Exercise the render filters the plan actually publishes, against
    // Core's opener and overlay shape.
    $GLOBALS['openerFilters'] = array();
    foreach ($plan['writes'] as $write) {
        if ('theme_bootstrap' !== $write['kind']) continue;
        $bootstrap = $write['payload']['data'];
        foreach (array('source', 'capturedArtworkSource') as $method) {
            if (!is_callable(array(NavigationOpenerRuntime::class, $method))) continue;
            $filter = NavigationOpenerRuntime::$method();
            if (str_contains($bootstrap, $filter)) eval($filter);
        }
    }
    $markup = implode('', array_column($plan['template_parts'], 'canonical_block_markup'));
    if ('' === $markup) $markup = implode('', array_column($plan['pages'], 'canonical_block_markup'));
    preg_match('~<header\b.*?</header>~s', $markup, $header);
    $candidate = preg_replace_callback('~<!-- wp:navigation (\{.*?\}) /-->~s', static function (array $match): string {
        $attrs = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
        $classes = htmlspecialchars($attrs['className'], ENT_QUOTES);
        $opener = '<button aria-label="Open menu" class="wp-block-navigation__responsive-container-open" data-wp-on--click="actions.openMenuOnClick"><svg viewBox="0 0 24 24"><path d="M4 8h16v2H4z M4 14h16v2H4z"/></svg></button>';
        $overlay = '<div class="wp-block-navigation__responsive-container"><div class="wp-block-navigation__responsive-close"><div class="wp-block-navigation__responsive-dialog"><button aria-label="Close menu" class="wp-block-navigation__responsive-container-close" data-wp-on--click="actions.closeMenuOnClick"><svg viewBox="0 0 24 24"><path d="m6 6 12 12m0-12L6 18" stroke="currentColor"/></svg></button><div class="wp-block-navigation__responsive-container-content"><ul class="wp-block-navigation__container"><li class="wp-block-navigation-item"><a href="#home">Home</a></li></ul></div></div></div></div>';
        $html = '<nav class="wp-block-navigation is-responsive ' . $classes . '">' . $opener . $overlay . '</nav>';
        foreach ($GLOBALS['openerFilters'] as $filter) $html = $filter($html, array('attrs' => $attrs));
        return $html;
    }, $header[0]);
    $css = '';
    foreach ($plan['assets'] as $asset) {
        if ('css' === ($asset['kind'] ?? '') && !str_ends_with($asset['path'] ?? '', '.editor-canvas.css')) $css .= $asset['content'] ?? '';
    }
    $cases[] = array('capture' => $capture, 'source' => $source, 'candidate' => $candidate, 'css' => $css);
}
echo json_encode($cases, JSON_THROW_ON_ERROR);
