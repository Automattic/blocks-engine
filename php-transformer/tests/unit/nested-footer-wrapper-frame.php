<?php
declare(strict_types=1);

/**
 * A page renders its header, its hero, then one wrapper holding the page's
 * own content and, as the wrapper's last child, the site footer. The frame
 * around the content must not end where that wrapper starts: the footer
 * reference moves to right after the wrapper when that renders the same, so
 * every post shares the `single` template with its article in post content,
 * and no page's copy lands in the generic page template.
 *
 * Site-wide resets and rules for popovers that are not shown do not stop the
 * move. A wrapper that paints, passes styles down or is read by a structural
 * selector keeps the footer where it is.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$compile = static function (string $extraCss): array {
    $css = '<style>.site-head{padding:12px}.hero{padding:40px}.article{max-width:640px}.site-foot{background:#123;color:#fff;padding:24px}' . $extraCss . '</style>';
    $header = '<header class="site-head"><a href="/">Acme</a><nav><a href="/about/">About</a><a href="/news/">News</a></nav><div class="menu" popover><a href="/">Home</a></div></header>';
    $footer = '<footer class="site-foot"><p>Acme Co, 1 Main St</p><a href="/about/">About</a></footer>';
    $document = static fn(string $title, string $body, string $head = ''): string => '<!doctype html><html><head><title>' . $title . '</title>' . $head . $css . '</head><body>' . $header . $body . '</body></html>';
    $files = array(
        'index.html' => $document('Home', '<section class="hero"><h1>Acme</h1></section><div class="shell"><p>Welcome home.</p>' . $footer . '</div>'),
        'about/index.html' => $document('About', '<section class="hero"><h1>About</h1></section><div class="shell"><p>About us.</p>' . $footer . '</div>'),
    );
    $list = '';
    foreach (array('first', 'second', 'third') as $i => $slug) {
        $title = ucfirst($slug) . ' story';
        $date = '2024-0' . ($i + 1) . '-10';
        $list .= '<a href="/news/' . $slug . '/">' . $title . '</a>';
        $files['news/' . $slug . '/index.html'] = $document(
            $title,
            '<section class="hero"><p class="date">' . $date . '</p><h1>' . $title . '</h1></section>'
                . '<div class="shell"><div class="article"><p>Body of ' . $title . '.</p><p>More of ' . $title . '.</p></div>' . $footer . '</div>',
            '<script type="application/ld+json">{"@type":"BlogPosting","headline":"' . $title . '","datePublished":"' . $date . '"}</script>'
        );
    }
    $files['news/index.html'] = $document('News', '<section class="hero"><h1>News</h1></section><div class="shell">' . $list . $footer . '</div>');
    return (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
};

// name => [extra CSS, footer lifted out of the wrapper]
$cases = array(
    'plain wrapper' => array('', true),
    'site-wide resets and a closed popover rule' => array('*,*::after{box-sizing:border-box}.menu[popover]:not(:popover-open){display:none}', true),
    'wrapper that paints' => array('.shell{padding-bottom:20px}', false),
    'wrapper that passes a color down' => array('.shell{color:#333}', false),
    'wrapper pseudo-element' => array('.shell::after{content:"";display:table}', false),
    'child selector through the wrapper' => array('.shell>footer{margin:0}', false),
    'last-child selector on the content' => array('.article:last-child{color:red}', false),
);
foreach ($cases as $name => [$extraCss, $lifted]) {
    $plan = $compile($extraCss);
    $templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
    $markup = implode("\n", array_merge(array_values($templates), array_column($plan['template_parts'], 'canonical_block_markup'), array_column($plan['pages'], 'canonical_block_markup')));
    $nested = 1 === preg_match('/<!-- wp:template-part \{"slug":"footer"[^}]*\} \/--><\/div><!-- \/wp:group -->/', $markup);
    if ($lifted === $nested) throw new RuntimeException($name . ': the footer ' . ($lifted ? 'moves out of' : 'stays in') . ' its wrapper.');
    if (!$lifted) continue;
    foreach ($plan['pages'] as $page) {
        if ('post' !== $page['post_type']) continue;
        $title = (string) preg_replace('/^news\/(\w+)\/index\.html$/', '$1', $page['source_path']);
        if ('single' !== ($page['route_template'] ?? 'single')) throw new RuntimeException($name . ': ' . $title . ' uses the single template, got ' . $page['route_template']);
        if (!str_contains($page['canonical_block_markup'], 'Body of ' . ucfirst($title) . ' story.')) throw new RuntimeException($name . ': ' . $title . ' keeps its article in post content.');
    }
    $single = (string) $templates['single'];
    foreach (array('<!-- wp:post-title', '<!-- wp:post-date', '<!-- wp:post-content', '"slug":"footer"') as $block) {
        if (!str_contains($single, $block)) throw new RuntimeException($name . ': the single template renders ' . $block . ': ' . $single);
    }
    foreach (array('single', 'page', 'index', '404') as $slug) {
        $rendered = (string) ($templates[$slug] ?? '');
        foreach ($plan['template_parts'] as $part) if (str_contains($rendered, '"slug":"' . $part['slug'] . '"')) $rendered .= $part['canonical_block_markup'];
        foreach (array('Body of', 'About us.', 'Welcome home.') as $copy) {
            if (str_contains($rendered, $copy)) throw new RuntimeException($name . ': the ' . $slug . ' template carries no page copy ("' . $copy . '").');
        }
    }
}

echo "nested-footer-wrapper-frame: passed\n";
