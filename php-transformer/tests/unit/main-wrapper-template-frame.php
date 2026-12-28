<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RouteLinks;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ShellExtraction;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\TemplateSlugs;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$style = <<<'HTML'
<style>
.hero {position:relative;min-height:min(86vh,760px);display:flex;align-items:flex-end;color:#fff;
  background:linear-gradient(180deg,rgba(20,20,22,.15),rgba(20,20,22,.78)),url("/images/coffee-bar.svg") center/cover no-repeat}
.hero .wrap {padding-bottom:88px;width:100%}
.roastery {padding:120px 40px;color:#fff;text-align:center;
  background:linear-gradient(rgba(28,18,12,.72),rgba(28,18,12,.72)),url("/images/roastery.svg");background-size:cover}
.story {padding:30px}.visit {padding:40px}
main.canvas {display:flex;flex-direction:column;color:#341f16;padding:12px}
main.canvas > .visit {border-top:2px solid currentColor}
</style>
HTML;
$header = '<header class="site-header"><a href="#top">Back to top</a><nav><a href="/">Home</a><a href="/about/">About</a></nav></header>';
$footer = '<footer class="site-footer"><p>Hours and directions</p></footer>';
$sections = <<<'HTML'
<section class="hero"><div class="wrap"><p>Small batches</p><h1>Morning Coffee</h1><p>Roasted by hand.</p><div class="hero-actions"><a class="btn" href="#story">Our Story</a><a class="btn" href="#visit">Visit</a></div></div></section>
<section id="story" class="story"><h2>Our Story</h2><p>Start with the beans.</p><img src="/images/pour-over.svg" alt="Pour over" /></section>
<section id="roastery" class="roastery"><h2>The Roastery</h2><p>Open on Saturdays.</p></section>
<section id="visit" class="visit"><h2>Visit</h2><p>Find us around the corner.</p></section>
HTML;
$svg = static fn(string $color): string => '<svg xmlns="http://www.w3.org/2000/svg" width="800" height="600"><rect width="800" height="600" fill="' . $color . '"/></svg>';
$fail = static function (string $message): never { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); };
// Each row gives the generic page anchor and the captured routes. A null
// route anchor uses a non-section main that must stay in post content.
$cases = array(
    'issue' => array('top', array('index.html' => array('top', false, true), 'about/index.html' => array('top', false, true))),
    'inline shell frame' => array('top', array('index.html' => array('top', true, true), 'about/index.html' => array('top', true, true))),
    'different opening' => array('top', array('index.html' => array('top', false, true), 'about/index.html' => array('aside', false, true), 'more/index.html' => array('top', false, true), 'details/index.html' => array('top', false, true), 'plain/index.html' => array(null, false, false))),
    'generic template has no main' => array(null, array('index.html' => array('top', false, true), 'about/index.html' => array('aside', false, false), 'more/index.html' => array(null, false, false), 'details/index.html' => array(null, false, false))),
    'single page' => array('top', array('index.html' => array('top', false, true))),
);
foreach ($cases as $case => [$genericAnchor, $routes]) {
    $files = array('images/coffee-bar.svg' => $svg('sienna'), 'images/roastery.svg' => $svg('brown'), 'images/pour-over.svg' => $svg('tan'));
    foreach ($routes as $path => [$anchor, $inside]) {
        $opening = '<main id="' . ($anchor ?? 'plain') . '" class="canvas">';
        $body = null === $anchor ? '<h1>Directions</h1><p>Find us around the corner.</p>' : $sections;
        $files[$path] = '<!doctype html><html><head><title>Morning Coffee</title>' . $style . '</head><body>'
            . ($inside ? $opening . $header . $body . $footer . '</main>' : $header . $opening . $body . '</main>' . $footer) . '</body></html>';
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
    $templates = ThemeTemplates::rendered($plan);
    $css = implode("\n", array_column(array_column(array_filter($plan['writes'], static fn(array $write): bool => str_ends_with($write['target_path'], '.css')), 'payload'), 'data'));
    if (!preg_match('~main\.canvas\s*>\s*\.visit\s*\{~', $css) || !preg_match('~main\.canvas\s*\{[^}]*display:\s*flex~', $css)) $fail("{$case}: the emitted stylesheet must keep the wrapper's child selector and layout");
    foreach ($plan['pages'] as $page) {
        $path = $page['source_path'];
        [$anchor, , $inTemplate] = $routes[$path];
        $content = $page['canonical_block_markup'];
        $route = TemplateSlugs::forPage($page);
        $template = $templates[$route] ?? $templates['page'];
        $slot = '<!-- wp:post-content {"className":"' . WordPressSitePlan::FRAME_CONTENT_CLASS . '"} /-->';
        if ($inTemplate) {
            $blocks = new BlockMarkupIndex($content);
            $sectionsByTag = array();
            foreach ($blocks->topLevel() as $block) {
                $token = (new BlockMarkupIndex(substr($content, $block['offset'], $block['length'])))->tokens()[0];
                $attrs = json_decode($token['attributes'], true);
                $sectionsByTag[] = array($token['name'], $attrs['tagName'] ?? null, explode(' ', $attrs['className'] ?? '')[0]);
                if ('inline shell frame' !== $case && 'contentOnly' !== ($attrs['templateLock'] ?? null)) $fail("{$case}/{$path}: sections must inherit the main's content-only lock");
            }
            if (array(array('cover', 'section', 'hero'), array('group', 'section', 'story'), array('cover', 'section', 'roastery'), array('group', 'section', 'visit')) !== $sectionsByTag) $fail("{$case}/{$path}: expected four top-level sections, in order");
            if (!preg_match('~<main\b[^>]*\bid="' . $anchor . '"[^>]*\bclass="[^"]*\bcanvas\b[^"]*"[^>]*>.*' . preg_quote($slot, '~') . '.*</main>~s', $template)) $fail("{$case}/{$path}: the slot must be inside the styled main");
            if (in_array($case, array('issue', 'different opening', 'generic template has no main'), true) && !preg_match('~"area":"header".*<main\b.*</main>.*"area":"footer"~s', $template)) $fail("{$case}/{$path}: bound shell parts must stay outside the main");
            if (str_contains($template, '"templateLock":"contentOnly"')) $fail("{$case}/{$path}: main must not lock the template");
        }
        if (1 !== preg_match_all('/<main\b/', $template . $content)) $fail("{$case}/{$path}: expected exactly one main landmark");
    }
    // With one page, page.html only renders pages added after the import.
    if ('single page' === $case) $templates += array(ThemeTemplates::AUTHORED_PAGE => $templates['page']);
    elseif (null === $genericAnchor ? str_contains($templates['page'], '<main') : !str_contains($templates['page'], 'id="' . $genericAnchor . '"')) $fail("{$case}: unexpected generic main");
    // A page added after the import has no sections of its own to space its text.
    $new = $templates[ThemeTemplates::AUTHORED_PAGE] ?? '';
    if (null !== $genericAnchor && 'inline shell frame' !== $case && (!str_contains($new, 'wp:post-title') || 1 !== substr_count($new, '<main') || str_contains($new, 'canvas'))) $fail("{$case}: a new page must keep its own titled column: " . $new);
}
// Shell extraction may already have shifted the full wrapper's binding.
$section = '<!-- wp:group {"tagName":"section"} --><section><!-- wp:paragraph --><p>Story</p><!-- /wp:paragraph --></section><!-- /wp:group -->';
$wrapper = '<!-- wp:group {"tagName":"main","templateLock":"contentOnly"} --><main>' . $section . '</main><!-- /wp:group -->';
$extraction = new ShellExtraction(new RouteLinks('', '', array(), array(), null, array(), array()));
foreach (array('unbound' => null, 'wrapper binding' => $wrapper, 'descendant binding' => '<!-- wp:paragraph --><p>Story</p><!-- /wp:paragraph -->') as $case => $search) {
    $page = array('source_path' => 'index.html', 'post_type' => 'page', 'entrypoint' => true, 'canonical_block_markup' => $wrapper);
    $binding = array('source_path' => 'index.html', 'search_block_markup' => $search);
    $declarations = null === $search ? array() : array(array('payload' => array('entities' => array(array('bindings' => array($binding))))));
    $result = $extraction->hoistInlineShellFrames(array($page), array(), $declarations);
    $locked = str_replace('"tagName":"section"', '"tagName":"section","templateLock":"contentOnly"', $section);
    if (('wrapper binding' === $case ? $wrapper : $locked) !== $result['pages'][0]['canonical_block_markup']) $fail("{$case}: preserve the binding and move the lock only if the wrapper moves");
}
echo "main-wrapper-template-frame: passed\n";
