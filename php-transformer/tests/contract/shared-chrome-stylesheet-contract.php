<?php
declare(strict_types=1);

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Contract\TransformerResult;
use Automattic\BlocksEngine\PhpTransformer\Css\CssIdent;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssCascade;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\BootstrapStyles;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\SharedChromeCases;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticCssCascade;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticStyleParityRunner;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DeadElementMarkers;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DocumentRootContext;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\SharedChromeStylesheets;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$orderedCss = static function (array $plan, string $route, bool $wrapLinkMedia = false): array {
    $enqueued = array();
    foreach ($plan['assets'] ?? array() as $asset) {
        if ('css' !== ($asset['kind'] ?? null)) continue;
        foreach ($asset['stylesheet_instances'] ?? array() as $instance) {
            if ($route !== ($instance['source_path'] ?? null)) continue;
            $content = (string) ($asset['content'] ?? '');
            $media = trim((string) ($instance['media'] ?? ''));
            $enqueued[(int) $instance['order']] = $wrapLinkMedia && '' !== $media && 'all' !== $media
                ? '@media ' . $media . '{' . $content . '}' : $content;
        }
    }
    ksort($enqueued);
    return $enqueued;
};

// StaticCssCascade has a fixed viewport. Filter media rules at the requested
// width while keeping the authored rule and stylesheet order.
$displayAtWidth = static function (DOMDocument $dom, DOMElement $element, array $enqueued, int $width): array {
    $css = '';
    (new CssStylesheetTransformer())->visitStyleRules(implode("\n", $enqueued), static function (string $selector, string $body, array $conditions) use (&$css, $width): void {
        foreach ($conditions as $condition) {
            if (str_starts_with($condition, '@media ') && !CssCascade::mediaConditionApplies(substr($condition, 7), $width, 16)) return;
        }
        $css .= $selector . '{' . $body . '}';
    });
    return (new StaticCssCascade($dom, $css))->resolve($element, array('display'), array());
};

// Issue #5428: author attribute selectors are lowered onto generated marker
// classes. A shared footer and a route section both carry the base
// `.container[data-v]` marker; only the section adds the equal-specificity
// `.container--flush[data-v]` override. Shared-chrome projection must not move
// the base marker rules into the shared-chrome stylesheet (enqueued after the
// route stylesheet) while the override stays on the route: on every route the
// override must still follow the base rules, so the flush section has no padding.
$css = 'body{margin:0}.site-header{padding:16px}.container{padding:0 24px}'
    . '.container[data-v-1]{padding-bottom:32px;padding-top:32px}'
    . '@media (min-width:600px){.container[data-v-1]{padding-bottom:48px;padding-top:48px}}'
    . '.container--flush[data-v-1]{padding-bottom:0;padding-top:0}'
    . '.site-footer{border-top:1px solid #000}';
$document = static fn (string $title): string => '<!doctype html><html><head><link rel="stylesheet" href="/site.css"></head><body>'
    . '<header class="site-header"><a href="/">Acme</a> <a href="/about/">About</a></header>'
    . '<main><section class="band"><div data-v-1="" class="container container--flush"><p>Welcome ' . $title . '</p></div></section></main>'
    . '<footer class="site-footer"><div data-v-1="" class="container"><p>Footer</p></div></footer>'
    . '</body></html>';

$cases['attribute marker cascade'] = array(
    'input' => array(
        'schema' => ArtifactCompiler::INPUT_SCHEMA,
        'entrypoint' => 'index.html',
        'files' => array(
            array('path' => 'index.html', 'content' => $document('Home')),
            array('path' => 'about/index.html', 'content' => $document('About')),
            array('path' => 'site.css', 'content' => $css),
        ),
    ),
    'expected' => static function (TransformerResult $result, Closure $assert) use ($orderedCss): void {
        $plan = $result->toWordPressSitePlanView()['wordpress_site_plan'];
        $assert(array() !== array_filter($plan['template_parts'] ?? array(), static fn (array $part): bool => 'footer' === ($part['area'] ?? null) && 'shared_shell' === ($part['placement']['kind'] ?? null)), 'The footer is a shared template part.');

        foreach (array('index.html', 'about/index.html') as $route) {
            $enqueued = $orderedCss($plan, $route);
            $effective = implode("\n", $enqueued);
            $base = max((int) strrpos($effective, 'padding-top:32px'), (int) strrpos($effective, 'padding-top:48px'));
            $flush = strrpos($effective, 'padding-top:0}');
            $assert($base > 0 && false !== $flush, 'On ' . $route . ' both the base and the flush rules are enqueued: ' . json_encode($enqueued));
            $assert($flush > $base, 'On ' . $route . ' the flush override follows the base attribute rules in enqueue order: ' . json_encode($enqueued));
        }
    },
);

// #8519: feed delivery the two already-projected arms of `.item-view .Header`.
// Only the posts carry the minted arm; their headers stay in post content.
$variant = 'be-rs-12345678';
$files = array('site.css' => '.page_body .widget{margin-bottom:16px}'
    . '.item-view .Header:where(:root:not(.' . $variant . ') *),.header-m-5:not(.x-c0):where(:root.' . $variant . ' *){margin-bottom:5px}');
// Keep a non-conflicting shared-chrome lift and enough off-route CSS to
// exercise route delivery as well as the initial shared-chrome split.
$files['site.css'] .= '.page_body .widget{outline-width:2px}';
for ($i = 0; $i < 150; ++$i) {
    $files['site.css'] .= '@media(min-width:' . (2000 + $i) . 'px){.page_body .widget:where(:root:not(.' . $variant . ') *){outline-offset:' . $i . 'px}}';
}
foreach (array('index.html', 'about.html', 'contact.html', 'posts/first.html', 'posts/second.html') as $i => $path) {
    $post = $i >= 3;
    $body = '<div id="layout" class="page_body" style="position:relative"><div class="backdrop" style="position:absolute;inset:0"></div>'
        . '<header id="site-top" class="site-top"><div id="Header1" class="widget Header' . ($post ? ' header-m-5' : '') . '"><p>'
        . ($post ? 'Post header ' . $i : 'Shared site name') . '</p></div></header>'
        . '<main><h1>Title ' . $i . '</h1><div class="widget"><p>Widget ' . $i . '</p></div></main></div>';
    if (!$post) {
        // Device document partition detaches the shared header from `.page_body`.
        $body = '<div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-document-scope="">' . $body . '</div>'
            . '<div class="data-blocks-engine-capture-mobile-document" data-blocks-engine-capture-document-scope="">'
            . preg_replace('/id="([^"]+)"/', 'id="$1--data-blocks-engine-capture-mobile"', $body) . '</div>';
    }
    $files[$path] = '<!doctype html><html' . ($post ? ' class="' . $variant . '"' : '') . '><head><link rel="stylesheet" href="/site.css">'
        . ($post ? '<meta property="article:published_time" content="2024-03-02T10:30:00Z">' : '')
        . '</head><body class="' . ($post ? 'item-view' : 'index-view') . '">' . $body . '</body></html>';
}
$cases['route-variant header margin survives detached chrome projection'] = array(
    'input' => array('entrypoint' => 'index.html', 'files' => $files),
    'expected' => static function (TransformerResult $result, Closure $assert): void {
        $plan = $result->toWordPressSitePlanView()['wordpress_site_plan'];
        $header = array_column($plan['template_parts'], null, 'area')['header'] ?? array();
        $assert('shared_shell' === ($header['placement']['kind'] ?? null), 'The ordinary pages hoist their header.');
        $assets = array_column($plan['assets'], 'content', 'target_path');
        $posts = array_filter($plan['pages'], static fn (array $page): bool => 'post' === $page['post_type']);
        $assert(2 === count($posts), 'Both minted-arm routes are posts.');
        foreach ($posts as $page) {
            $route = $page['source_path'];
            $dom = HtmlSerialization::parseDocument('<html><body>' . StaticStyleParityRunner::candidateHtmlFromSerializedBlocks($page['canonical_block_markup']) . '</body></html>');
            foreach ($page['document_metadata']['root_attributes'] as $name => $value) $dom->documentElement->setAttribute($name, $value);
            $widget = $dom->getElementById('Header1');
            $assert($widget instanceof DOMElement && str_contains($widget->getAttribute('class'), 'header-m-5'), $route . ' keeps the minted header in content.');
            $css = '';
            $routeCopy = $sharedLift = false;
            foreach (ThemeBootstrap::documentStylesheets($plan, $route) as $sheet) {
                if ('editor' === $sheet['stylesheet_target']) continue;
                $target = $sheet['target_path'];
                $content = $assets[$target] ?? '';
                $css .= "\n" . $content;
                $routeCopy = $routeCopy || str_contains($target, '/site.route-');
                $sharedLift = $sharedLift || (str_contains($target, '/shared-chrome-') && str_contains($content, 'outline-width:2px'));
            }
            $cascade = new StaticCssCascade($dom, $css);
            $resolved = $cascade->resolve($widget, array('margin-bottom'), array());
            $assert('5px' === ($resolved['margin-bottom'] ?? null), $route . ' header must resolve to 5px, got ' . json_encode($resolved));
            $otherWidget = (new DOMXPath($dom))->query('//main//*[contains(concat(" ", @class, " "), " widget ")]')->item(0);
            $assert($otherWidget instanceof DOMElement && array('margin-bottom' => '16px') === $cascade->resolve($otherWidget, array('margin-bottom'), array()), $route . ' keeps the base margin on the content widget.');
            $assert($routeCopy && $sharedLift, $route . ' loads the source route copy and the non-conflicting shared lift.');
        }
    },
);

/*
 * A site builder writes one stylesheet per breakpoint, all under the same
 * media condition. The phone row carries two classes: the base sheet shows
 * it (`.frame .bar{display:flex}`) and a later sheet hides it at desktop
 * width (`.frame .hide-wide{display:none}`). Equal specificity, so the later
 * hide wins. The detached footer also carries `.bar`, so a re-anchored copy
 * of the base rule is lifted into shared chrome, while the hide stays on the
 * route. Another breakpoint sheet after the hide lifts chrome rules under the
 * same condition. Folding both lifted slices into one shared stylesheet would
 * load the base copy after the route's hide, and the row would show.
 */
$frame = static function (string $suffix, string $title): string {
    return '<div id="frame' . $suffix . '" class="frame">'
        . '<header id="top' . $suffix . '"><a href="/">Example</a><nav><a href="/">Home</a><a href="/about/">About</a><a href="/events/">Events</a></nav></header>'
        . '<main id="pages' . $suffix . '"><h1>' . $title . '</h1><div class="bar hide-wide"><p>Phone row on ' . $title . '</p></div><p>' . $title . ' body copy.</p></main>'
        . '<footer id="bottom' . $suffix . '"><div class="bar"><p>Footer note</p></div></footer></div>';
};
$files = array('site.css' => '.data-blocks-engine-capture-mobile-document{display:none}@media(max-width:767px){.data-blocks-engine-capture-desktop-document{display:none}.data-blocks-engine-capture-mobile-document{display:block}}');
foreach (array('index.html' => 'Home', 'about/index.html' => 'About', 'events/index.html' => 'Events') as $path => $title) {
    $body = '';
    foreach (array('desktop' => '', 'mobile' => '--data-blocks-engine-capture-mobile') as $device => $suffix) {
        $body .= '<div class="data-blocks-engine-capture-' . $device . '-document" data-blocks-engine-capture-document-scope="">' . $frame($suffix, $title) . '</div>';
    }
    $files[$path] = '<!doctype html><html><head><meta charset="utf-8"><title>' . $title . '</title><link rel="stylesheet" href="/site.css">'
        . '<style media="(min-width:1024px)">.frame .bar{display:flex;gap:8px}</style>'
        . '<style media="(min-width:1024px)">.frame .hide-wide{display:none}</style>'
        . '<style media="(min-width:1024px)">.frame .bar{padding:2px}</style>'
        . '</head><body>' . $body . '</body></html>';
}

$cases['consolidated breakpoint cascade order'] = array(
    'input' => array('entrypoint' => 'index.html', 'files' => $files),
    'options' => array(1440 => 'none', 1024 => 'none'),
    'expected' => static function (TransformerResult $result, Closure $assert, array $displays) use ($orderedCss, $displayAtWidth): void {
        $plan = $result->toArray()['source_reports']['wordpress_site_plan'];
        $footer = array_values(array_filter($plan['template_parts'] ?? array(), static fn (array $part): bool => 'footer' === ($part['area'] ?? null)))[0] ?? array();
        $assert('shared_shell' === ($footer['placement']['kind'] ?? null), 'The footer is hoisted into a detached shared part.');
        $shared = array_filter($plan['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? null) && str_contains((string) ($asset['target_path'] ?? ''), 'shared-chrome-') && str_contains((string) $asset['content'], 'display:flex'));
        $assert(array() !== $shared, 'The base rule for the footer class is lifted into shared chrome.');

        foreach ($plan['pages'] as $page) {
            $route = (string) $page['source_path'];
            $dom = new DOMDocument();
            @$dom->loadHTML('<div class="frame">' . StaticStyleParityRunner::candidateHtmlFromSerializedBlocks((string) $page['canonical_block_markup']) . '</div>');
            $row = (new DOMXPath($dom))->query('//*[contains(concat(" ", normalize-space(@class), " "), " hide-wide ")]')->item(0);
            $assert($row instanceof DOMElement, $route . ' keeps the phone row.');
            $enqueued = $orderedCss($plan, $route, true);
            foreach ($displays as $width => $display) {
                $resolved = $displayAtWidth($dom, $row, $enqueued, $width);
                $assert($display === ($resolved['display'] ?? null), $route . ' phone row at ' . $width . 'px: expected display ' . $display . ', got ' . json_encode($resolved));
            }
        }
    },
);

// Issue #6337: the shared marker and page subject projections must have the
// same weight, so the later mobile rule wins just as it does in the source.
$document = <<<'HTML'
<!doctype html><html><head><meta charset="utf-8"><title>Title hide</title><style>
body{margin:0;font-family:sans-serif}header{background:#222;color:#fff}
.row{display:table;min-width:100%;table-layout:fixed}.cell{display:table-cell;vertical-align:middle;width:420px}.navc{display:table-cell;text-align:right}
.logo{height:56px;vertical-align:middle}
.t{display:inline-block;vertical-align:middle}
.h.t{display:none}
.cell .t{display:inline-block;line-height:1;max-width:380px;overflow:hidden;padding:16px 12px;text-overflow:ellipsis}
@media only screen and (max-width:479px){.cell>.t{max-width:calc(100vw - 56px)}.h.t{display:none}}
</style></head><body><header><div class="row"><div class="cell"><a class="home" href="/" style="color:#fff"><img src="/media/logo.png" class="logo" alt="" aria-label="Site home"><span class="t h">Cycle Title, PLLC</span></a></div><div class="navc"><a href="/about/" style="color:#fff">About</a></div></div></header><main><h1>Hello</h1></main></body></html>
HTML;

$cases['responsive rich-text specificity'] = array(
    'input' => array(
        'schema' => ArtifactCompiler::INPUT_SCHEMA,
        'entrypoint' => 'index.html',
        'files' => array(
            array('path' => 'index.html', 'content' => $document),
            array('path' => 'about/index.html', 'content' => str_replace('<h1>Hello</h1>', '<h1>About</h1>', $document)),
        ),
    ),
    'options' => array(390 => 'none', 479 => 'none', 480 => 'inline-block', 1000 => 'inline-block'),
    'expected' => static function (TransformerResult $result, Closure $assert, array $displays) use ($orderedCss, $displayAtWidth): void {
        $plan = $result->toWordPressSitePlanView()['wordpress_site_plan'];
        $headers = array_values(array_filter($plan['template_parts'] ?? array(), static fn (array $part): bool => 'header' === ($part['area'] ?? null) && 'shared_shell' === ($part['placement']['kind'] ?? null)));
        $assert(1 === count($headers), 'The two pages still extract a shared header.');
        $sharedStyles = array_filter($plan['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? null) && str_contains($asset['target_path'] ?? '', 'shared-chrome-'));
        $assert(array() !== $sharedStyles, 'Shared-chrome stylesheet extraction remains enabled.');
        $markup = $headers[0]['canonical_block_markup'];
        $dom = new DOMDocument();
        @$dom->loadHTML(StaticStyleParityRunner::candidateHtmlFromSerializedBlocks($markup));
        $title = (new DOMXPath($dom))->query('//mark[contains(@style, "--blocks-engine-richtext-marker:")]')->item(0);
        $assert($title instanceof DOMElement, 'The title is lowered to a rich-text mark.');
        foreach (array('index.html', 'about/index.html') as $route) {
            $enqueued = $orderedCss($plan, $route);
            foreach ($displays as $width => $display) {
                $resolved = $displayAtWidth($dom, $title, $enqueued, $width);
                $assert($display === ($resolved['display'] ?? null), $route . ' title at ' . $width . 'px: expected ' . $display . ', got ' . json_encode($resolved));
            }
        }
    },
);

// One authored rule styles the header button and a hero button, so lowering
// groups both controls in one selector. The hero's later, equally specific
// rule wins in the source. Shared chrome loads after the route stylesheet, so
// the grouped rule must lift only the header's alternative.
$css = '.page .btn{display:block;background:#123456;color:#fff;padding:10px 20px}.page .cta{display:flex;justify-content:center}';
$document = static fn (string $route, string $main): string => '<!doctype html><html><head><style>' . $css . '</style></head><body><div class="page">'
    . '<header data-route="' . $route . '"><a class="btn" href="tel:+100">Call</a></header>'
    . '<main>' . $main . '</main></div></body></html>';

$cases['grouped control selector alternatives'] = array(
    'input' => array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => $document('home', '<h1>Home</h1><div class="hero"><a class="btn cta" href="about.html">Quote</a></div>'),
        'about.html' => $document('about', '<h1>About</h1><p>Text</p>'),
    )),
    'expected' => static function (TransformerResult $result, Closure $assert): void {
        $plan = $result->toArray()['source_reports']['wordpress_site_plan'];
        $header = current(array_filter($plan['template_parts'], static fn (array $part): bool => 'header' === ($part['area'] ?? null)));
        $assert(is_array($header), 'The equal compiled headers share one part.');
        $home = current(array_filter($plan['pages'], static fn (array $page): bool => str_contains($page['canonical_block_markup'], 'Quote')));
        $assert(1 === preg_match('/blocks-engine-control-[a-f0-9]{12}-\d+/', $home['canonical_block_markup'], $hero), 'The hero link lowers to a control.');
        $hero = $hero[0];
        $assert(!str_contains($header['canonical_block_markup'], $hero), 'The hero control is route content.');

        $routeCss = ''; $chromeCss = '';
        foreach ($plan['assets'] as $asset) {
            if ('css' !== ($asset['kind'] ?? null)) continue;
            if (str_contains((string) ($asset['target_path'] ?? ''), '/shared-chrome-')) $chromeCss .= $asset['content'];
            elseif (str_contains((string) $asset['content'], $hero)) $routeCss .= $asset['content'];
        }
        $assert(!str_contains($chromeCss, $hero), 'Shared chrome lifts no alternative naming route content.');
        $block = strpos($routeCss, 'display:block');
        $flex = strpos($routeCss, 'display:flex');
        $assert(false !== $block && false !== $flex && $block < $flex, 'The route keeps the hero alternative before its later rule.');
    },
);

// The phone frame is nested in the desktop document, not a sibling document.
$fixture = (string) file_get_contents(__DIR__ . '/fixtures/nested-device-only-shared-chrome.html');
// The capture's selection script chooses the device at runtime.
$head = '<script ' . CaptureEvidence::DEVICE_SELECTION . '=""></script>';
foreach (array('mobile', 'desktop') as $device) {
    $head .= '<link rel="stylesheet" href="/' . $device . '.css" media="not all" '
        . CaptureEvidence::DEVICE_STYLE . '="' . $device . '" ' . CaptureEvidence::SOURCE_MEDIA . '="all">';
}
$fixture = str_replace('</head>', $head . '</head>', $fixture);
$selector = ':where([data-blocks-engine-capture-device-document="desktop"]) [data-x="phone-grid"]';
$inlineFixture = str_replace(
    '<link rel="stylesheet" href="/desktop.css" media="not all" ' . CaptureEvidence::DEVICE_STYLE . '="desktop" ' . CaptureEvidence::SOURCE_MEDIA . '="all">',
    '<style media="not all" ' . CaptureEvidence::DEVICE_STYLE . '="desktop" ' . CaptureEvidence::SOURCE_MEDIA . '="all">' . $selector . '{--w:980px;--inline:1}</style>',
    $fixture
);

$cases['linked and inline device selection'] = array(
    'input' => array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => str_replace('TITLE', 'Home', $fixture),
        'about/index.html' => str_replace('TITLE', 'About', $fixture),
        'testimonials/index.html' => str_replace('TITLE', 'Testimonials', $inlineFixture),
        'mobile.css' => $selector . '{--w:320px}',
        'desktop.css' => $selector . '{--w:980px}',
    )),
    'expected' => static function (TransformerResult $compiled, Closure $assert): void {
        $result = $compiled->toArray();
        $plan = $result['source_reports']['wordpress_site_plan'] ?? null;
        if (!is_array($plan)) throw new RuntimeException('Device selection fixture must compile a site plan.');
        foreach (array('header', 'footer') as $area) {
            if (!array_filter($plan['template_parts'], static fn(array $part): bool => $area === ($part['area'] ?? null))) {
                throw new RuntimeException('Fixture must extract shared ' . $area . ' chrome.');
            }
        }
        $assets = array_column($plan['assets'], null, 'source_path');
        $seen = array();
        $seenInline = false;
        foreach ($plan['assets'] as $asset) {
            if ('css' !== ($asset['kind'] ?? null) || 'editor' === ($asset['stylesheet_target'] ?? null)) continue;
            foreach (array('desktop' => '980px', 'mobile' => '320px') as $device => $value) {
                if (!str_contains((string) ($asset['content'] ?? ''), '--w:' . $value)) continue;
                $seen[$device] = true;
                if ('desktop' === $device && str_starts_with((string) $asset['source_path'], 'inline/')) $seenInline = true;
                $instances = $asset['stylesheet_instances'] ?? $assets[$asset['stylesheet_parent'] ?? '']['stylesheet_instances'] ?? array();
                if (array() === $instances) throw new RuntimeException('Device rules must have selection-controlled stylesheet instances: ' . $asset['target_path']);
                foreach ($instances as $instance) {
                    if ($device !== ($instance[CaptureEvidence::DEVICE_STYLE] ?? null)
                        || 'not all' !== $instance['media']
                        || 'all' !== ($instance[CaptureEvidence::SOURCE_MEDIA] ?? null)) {
                        throw new RuntimeException($asset['target_path'] . ' exposes ' . $value . ' outside its ' . $device . ' selection.');
                    }
                }
            }
        }
        if (!isset($seen['desktop'], $seen['mobile'])) throw new RuntimeException('Both device values must survive compilation.');
        if (!$seenInline) throw new RuntimeException('Inline desktop rules must survive as selection-controlled instances.');
    },
);

// Per-device stylesheets share a document gate; only the link's capture device
// style keeps the mobile rule off desktop. Their chrome slices must stay apart.
$head = '<script data-blocks-engine-capture-device-selection=""></script>';
$files = array();
foreach (array('desktop' => 980, 'mobile' => 320) as $device => $width) {
    $head .= '<link rel="stylesheet" href="' . $device . '.css" media="not all" data-blocks-engine-capture-source-media="all" data-blocks-engine-capture-device-style="' . $device . '">';
    $files[$device . '.css'] = ':where([data-blocks-engine-capture-device-document="desktop"]) header .bar{width:' . $width . 'px;padding:10px}';
}
foreach (array('index', 'one', 'two', 'three') as $route) {
    $files[$route . '.html'] = '<!doctype html><html><head><title>' . $route . '</title>' . $head . '</head><body>'
        . '<div data-blocks-engine-capture-document-scope="" data-blocks-engine-capture-device-document="desktop">'
        . '<header><div class="bar"><a href="index.html">Home</a></div></header><main><h1>' . $route . '</h1></main></div></body></html>';
}

$cases['device-specific shared stylesheet slices'] = array(
    'input' => array('entrypoint' => 'index.html', 'files' => $files),
    'expected' => static function (TransformerResult $result, Closure $assert): void {
        $plan = $result->toArray()['source_reports']['wordpress_site_plan'];
        WordPressSitePlan::assertValid($plan);

        $widths = array();
        foreach ($plan['assets'] as $asset) {
            if (preg_match_all('/width:(\d+)px/', str_contains($asset['target_path'] ?? '', '/shared-chrome-') ? $asset['content'] : '', $match)) $widths[$asset['target_path']] = array_unique($match[1]);
        }
        $bootstrap = array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data'];
        $links = array();
        foreach (BootstrapStyles::routes($bootstrap) as $route) foreach ($route as [$path, $media, $attributes]) {
            if (str_starts_with($path, 'assets/css/shared-chrome-') && isset($attributes['data-blocks-engine-capture-device-style'])) $links[] = array($path, $media, $attributes['data-blocks-engine-capture-device-style']);
        }
        $devices = array();
        foreach ($links as [$path, $media, $device]) {
            if (('desktop' === $device ? 'all' : 'not all') !== $media) throw new RuntimeException('Wrong initial media for the ' . $device . ' chrome slice: ' . $media);
            $devices[$path][$device] = true;
        }
        $expected = array('desktop' => array('980'), 'mobile' => array('320'));
        $actual = array();
        foreach ($widths as $path => $values) $actual[implode(' ', array_keys($devices[$path] ?? array()))] = array_values($values);
        ksort($actual);
        if ($expected !== $actual) throw new RuntimeException('Each device style owns its own chrome slice: ' . json_encode($actual));
    },
);

// Every route shares one header and links the same author stylesheets. A
// titled rel="stylesheet" is the document's preferred stylesheet set, so it
// applies on every route; an alternate set and a disabled sheet do not. The
// rules name the chrome run in context (`header .login`), so they keep the
// run's own marker arm that shared-chrome extraction lifts; a context-free
// `.login` reaches it through the constant richtext subject arm instead.
$page = static fn(string $title): string => '<!doctype html><html><head>'
    . '<link rel="stylesheet" title="theme" href="theme.css">'
    . '<link rel="alternate stylesheet" title="contrast" href="contrast.css">'
    . '<link rel="stylesheet" href="off.css" disabled>'
    . '</head><body><header class="masthead"><nav><a href="/index.html">Home</a><a href="/about.html">About</a></nav><span class="login">Log in</span></header><main><h1>' . $title . '</h1></main></body></html>';

$cases['preferred versus alternate and disabled stylesheet sets'] = array(
    'input' => array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => $page('Home'),
        'about.html' => $page('About'),
        'theme.css' => 'header .login{color:#c00}@media (max-width:600px){header .login{display:none}}',
        'contrast.css' => 'header .login{color:#ff0}',
        'off.css' => 'header .login{color:#0f0}',
    )),
    'expected' => static function (TransformerResult $result, Closure $assert): void {
        $plan = $result->toArray()['source_reports']['wordpress_site_plan'];
        WordPressSitePlan::assertValid($plan);

        $describe = static fn(): string => json_encode(array_map(static fn(array $asset): array => array($asset['path'] ?? null, $asset['source_path'] ?? null, $asset['stylesheet_activation'] ?? null), $plan['assets']));
        $assert(1 === count(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null))), 'The header is shared.');
        $shared = array_values(array_filter($plan['assets'], static fn(array $asset): bool => str_starts_with((string) ($asset['path'] ?? ''), 'assets/css/shared-chrome-')));
        $theme = array_values(array_filter($shared, static fn(array $asset): bool => str_contains((string) ($asset['content'] ?? ''), 'display:none')));
        $assert(1 === count($theme), 'The preferred titled stylesheet\'s chrome rules move into a site-wide shared-chrome stylesheet: ' . $describe());
        $assert(array('kind' => 'global') === ($theme[0]['scopes'][0] ?? null) && str_contains((string) $theme[0]['content'], '#c00'), 'The shared-chrome stylesheet applies on every route.');
        $assert('theme' === ($theme[0]['stylesheet_activation']['title'] ?? null) && true === ($theme[0]['stylesheet_activation']['active'] ?? null), 'The shared copy stays in its stylesheet set.');
        $assert(array() === array_filter($shared, static fn(array $asset): bool => str_contains((string) ($asset['content'] ?? ''), '#ff0') || str_contains((string) ($asset['content'] ?? ''), '#0f0')), 'Alternate and disabled stylesheets are not promoted: ' . $describe());
    },
);

/**
 * Atomic-CSS site builders emit per-page utility classes: one class name can
 * hide content in one page's stylesheet and size it in another's. When such a
 * class sits in a hoisted footer and in route content, each stylesheet's rule
 * reaching it through the footer's former ancestors (`.x .u-wide`) lifts a
 * re-anchored copy into the global shared chrome stylesheet. That copy keeps
 * the `.x` arm, so without a route gate one page's `display:none` hides every
 * other page's content. Each copy stays gated to the routes loading its sheet.
 */
$page = static function (string $title, string $sheet, string $main): string {
    $documents = '';
    foreach (array('desktop', 'mobile') as $device) {
        $documents .= '<div class="data-blocks-engine-capture-' . $device . '-document" data-blocks-engine-capture-document-scope=""><div class="x">'
            . '<main>' . $main . '</main>'
            . '<div class="site-footer" data-aid="FOOTER_SECTION"><div class="u-wide"><p>&copy; Studio</p></div></div>'
            . '</div></div>';
    }
    return '<!doctype html><html><head><title>' . $title . '</title><style>body{margin:0}.site-footer{background:#eee;padding:40px}'
        . '@media(max-width:600px){.data-blocks-engine-capture-desktop-document{display:none}}@media(min-width:601px){.data-blocks-engine-capture-mobile-document{display:none}}</style>'
        . '<link rel="stylesheet" href="/assets/common.css"><link rel="stylesheet" href="/' . $sheet . '"></head><body>' . $documents . '</body></html>';
};

$cases['route-local gates on lifted footer utilities'] = array(
    'input' => array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => $page('Home', 'assets/wide.css', '<section class="u-wide"><h1>Welcome</h1><p>About us.</p></section>'),
        'notes/index.html' => $page('Notes', 'assets/wide.css', '<section class="u-wide"><h1>Notes</h1><p>Latest notes.</p></section>'),
        'news/index.html' => $page('News', 'assets/wide.css', '<section class="u-wide"><h1>News</h1><p>Latest news.</p></section>'),
        'account/index.html' => $page('Account', 'assets/account.css', '<section><h1>Sign in</h1><p>Enter your email.</p></section>'),
        'assets/common.css' => '.x .u-wide{min-width:0}',
        'assets/wide.css' => '.x .u-wide{max-width:100%}',
        'assets/account.css' => '.x .u-wide{display:none}',
    )),
    'expected' => static function (TransformerResult $result, Closure $assert): void {
        $plan = $result->toArray()['source_reports']['wordpress_site_plan'];
        $failures = array();
        $footer = array_values(array_filter($plan['template_parts'], static fn (array $part): bool => 'footer' === ($part['area'] ?? null)))[0] ?? array();
        if ('shared_shell' !== ($footer['placement']['kind'] ?? null) || !in_array('x', (array) ($footer['ancestor_context']['classes'] ?? array()), true)) $failures[] = 'expected one footer hoisted out of `.x`.';
        if (!str_contains((string) ($footer['canonical_block_markup'] ?? ''), 'u-wide')) $failures[] = 'the hoisted footer no longer carries `.u-wide`.';

        $routeClass = array();
        foreach ($plan['pages'] as $document) $routeClass[(string) $document['source_path']] = (string) DocumentRootContext::stampedRouteClass($document);
        $wide = array($routeClass['index.html'], $routeClass['notes/index.html'], $routeClass['news/index.html']);
        sort($wide, SORT_STRING);
        $expected = array(
            'display:none' => ':where(:root:is(.' . $routeClass['account/index.html'] . ')) ',
            'max-width:100%' => ':where(:root:is(.' . implode(',.', $wide) . ')) ',
            'min-width:0' => '',
        );
        $seen = array();
        $transformer = new CssStylesheetTransformer();
        foreach ($plan['assets'] as $asset) {
            if ('css' !== ($asset['kind'] ?? null) || !str_starts_with((string) ($asset['path'] ?? ''), 'assets/css/shared-chrome-')) continue;
            $transformer->transformStyleRules((string) $asset['content'], static function (string $prelude, string $body) use ($expected, &$seen, &$failures): string {
                foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $arm) {
                    if (!str_ends_with($arm, ' .u-wide')) continue;
                    foreach (array_intersect(explode(';', $body), array_keys($expected)) as $declaration) {
                        $seen[$declaration] = true;
                        if (!str_contains($arm, ':has(> ')) $failures[] = "$declaration copy no longer reaches the hoisted footer: $arm";
                        $gate = $expected[$declaration];
                        if ('' === $gate ? str_contains($arm, 'be-r-') : !str_starts_with($arm, $gate)) $failures[] = "$declaration copy has the wrong route gate: $arm";
                    }
                }
                return $prelude . '{' . $body . '}';
            });
        }
        foreach (array_diff_key($expected, $seen) as $declaration => $gate) $failures[] = "shared chrome lost the $declaration footer copy.";
        $assert(array() === $failures, implode("\n- ", $failures));
    },
);

// Every page carries the same header, whose call to action hides part of its
// label with a class used nowhere else. The pages' main regions carry
// different styled classes, so each route's copy of the header gets its own
// context-seeded rich-text marker, and the shared stylesheet projects into one
// variant per route. Only one copy of the header is emitted, as the shared
// part, so every other copy's marker is named by CSS and carried by nothing.
// The hidden-label rule names the label in context (`header .sr-only`): a
// context-free `.sr-only` reaches every copy through the constant richtext
// subject arm and names no marker at all.
$css = 'header .sr-only{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)}.cta{border:1px solid}'
    . '.home{padding:2em}.post{padding:1em}.legal{padding:0}.note{margin:0}';
$nav = static fn (string $current): string => implode('', array_map(
    static fn (string $slug, string $label): string => '<a href="' . $slug . '.html"' . ($slug === $current ? ' aria-current="page"' : '') . '>' . $label . '</a>',
    array('index', 'a', 'b', 'c'),
    array('Home', 'A', 'B', 'C')
));
$page = static fn (string $slug, string $title, string $main): string => '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="site.css"></head><body>'
    . '<header><a href="index.html">Acme</a><nav>' . $nav($slug) . '</nav><a class="cta" href="c.html">Start<span class="sr-only"> a project</span></a></header>'
    . '<main class="' . $main . '"><h1>' . $title . '</h1><p>' . $title . ' page.</p></main><footer><p>Acme Ltd</p></footer></body></html>';

$cases['dead rich-text markers after extraction'] = array(
    'input' => array(
        'entrypoint' => 'index.html',
        'files' => array(
            'site.css' => $css,
            'index.html' => $page('index', 'Home', 'home'),
            'a.html' => $page('a', 'Alpha', 'post'),
            'b.html' => $page('b', 'Beta', 'legal'),
            'c.html' => $page('c', 'Gamma', 'note'),
        ),
    ),
    'expected' => static function (TransformerResult $result, Closure $assert): void {
        $plan = $result->toWordPressSitePlanView()['wordpress_site_plan'];
        $markers = static fn (string $text): array => preg_match_all('/blocks-engine-richtext-[a-f0-9]+-\d+/', $text, $matches) ? array_values(array_unique($matches[0])) : array();
        $markup = '';
        foreach (array_merge($plan['pages'] ?? array(), $plan['template_parts'] ?? array(), $plan['templates'] ?? array()) as $unit) {
            $markup .= (string) ($unit['canonical_block_markup'] ?? '');
        }
        $live = array_fill_keys($markers($markup), true);
        $headerMarkers = array();
        foreach ($plan['template_parts'] ?? array() as $part) {
            if ('header' === ($part['area'] ?? null)) $headerMarkers = array_merge($headerMarkers, $markers((string) ($part['canonical_block_markup'] ?? '')));
        }
        $assert(1 === count($headerMarkers), 'The shared header carries one rich-text marker for its hidden label.');

        // What visitors load; an editor-only copy of a stylesheet holds the same rules.
        $chrome = array_values(array_filter($plan['assets'] ?? array(), static fn (array $asset): bool => str_contains((string) ($asset['target_path'] ?? ''), 'shared-chrome-') && 'editor' !== ($asset['stylesheet_target'] ?? 'both')));
        $chromeCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $chrome));
        $dead = array_diff($markers($chromeCss), array_keys($live));
        $assert(array() === $dead, 'Global chrome stylesheets name no rich-text marker absent from emitted markup: ' . implode(', ', $dead));
        $assert(1 === count($chrome), 'Route copies of the header no longer each ship their own global chrome stylesheet; got ' . count($chrome) . '.');

        // The marked header label keeps its hidden-text rule, and `.sr-only` still
        // reaches any other element carrying the class.
        // The label prints its marker in its style attribute, so the rule names that spelling alone.
        $assert(str_contains($markup, 'style="--blocks-engine-richtext-marker:' . $headerMarkers[0] . '"'), 'The header label prints its marker as a style.');
        $assert(str_contains($chromeCss, 'mark[style*="' . $headerMarkers[0] . '"]'), 'The live header marker keeps its projected rule.');
        $assert(1 === preg_match('/(?:^|}|,)header \.sr-only\{position:absolute/', $chromeCss), 'A rule whose only marker was dead keeps its plain class selector.');
        $assert(str_contains($chromeCss, '.cta{border:1px solid}'), 'Authored chrome rules are unchanged.');
    },
);

// Pruning keeps what each selector matches and its specificity.
$prune = (new ReflectionMethod(DeadElementMarkers::class, 'withoutDead'))->getClosure(null);
$live = array('blocks-engine-richtext-aaaaaaaaaaaa-0' => true, 'blocks-engine-control-aaaaaaaaaaaa-0' => true);
$pruning = array(
    '.sr-only:not(:where(.blocks-engine-richtext-bbbbbbbbbbbb-0))' => '.sr-only',
    '.sr-only:not(:where(.blocks-engine-richtext-aaaaaaaaaaaa-0,.blocks-engine-richtext-bbbbbbbbbbbb-0))' => '.sr-only:not(:where(.blocks-engine-richtext-aaaaaaaaaaaa-0))',
    '.a :not(:where(.blocks-engine-richtext-bbbbbbbbbbbb-0))' => '.a *',
    '.a>:not(:where(.blocks-engine-richtext-bbbbbbbbbbbb-0)):hover' => '.a>:hover',
    ':where(span[data-blocks-engine-richtext-marker="blocks-engine-richtext-bbbbbbbbbbbb-0"]):not(.x)' => null,
    ':where(.blocks-engine-role-control,span[data-blocks-engine-richtext-marker="blocks-engine-richtext-bbbbbbbbbbbb-0"])' => ':where(.blocks-engine-role-control)',
    '.blocks-engine-richtext-bbbbbbbbbbbb-0 .x' => null,
    '.x:not(.blocks-engine-richtext-bbbbbbbbbbbb-0)' => '.x:not(.blocks-engine-richtext-bbbbbbbbbbbb-0)',
    '.blocks-engine-richtext-aaaaaaaaaaaa-0' => '.blocks-engine-richtext-aaaaaaaaaaaa-0',
    // Control and semantic markers name one carrier element too: another
    // route's copy of a cookie banner's buttons.
    ':where(.blocks-engine-control-aaaaaaaaaaaa-0,.blocks-engine-control-bbbbbbbbbbbb-0,.blocks-engine-semantic-bbbbbbbbbbbb-0):not(.be-c-0)' => ':where(.blocks-engine-control-aaaaaaaaaaaa-0):not(.be-c-0)',
    '#banner :where(.blocks-engine-semantic-bbbbbbbbbbbb-0)' => null,
);
foreach ($pruning as $selector => $expected) {
    $cases['prune ' . $selector] = array(
        'input' => $selector,
        'options' => $live,
        'actual' => $prune,
        'expected' => $expected,
    );
}

// The header is styled by authored class and id rules that each page carries in
// its own inline <style>, so every copy is page-scoped. Once the header becomes
// one shared template part, those rules must reach every page that renders it.
// The route owns `.route-grid`, which must stay route-scoped.
$css = '#site-chrome{position:sticky;top:0}.site-header{display:flex;gap:24px;background:#dddcff}'
    . '.site-header .brand{font-size:28px;color:#275f49}'
    . '@media (max-width:700px){.site-header .brand{font-size:20px}}'
    . '#site-root .site-header .brand{letter-spacing:2px}'
    . '.container{max-width:960px}'
    . '.route-grid{display:grid;grid-template-columns:1fr 1fr}';
$header = static fn (string $home, string $about): string => '<header id="site-chrome" class="site-header"><p class="brand">Acme</p>'
    . '<div class="container"><nav><a href="' . $home . '">Home</a><a href="' . $about . '">About</a></nav></div></header>';
$document = static fn (string $headerHtml, string $main): string => '<!doctype html><html><head><style>' . $css . '</style></head><body>'
    . '<div id="site-root">' . $headerHtml . '<div class="route-grid"><div class="container">' . $main . '</div></div></div></body></html>';

$cases['authored header rules and in-place ancestry'] = array(
    'input' => array(
        'entrypoint' => 'index.html',
        'files' => array(
            'index.html' => $document($header('index.html', 'about.html'), '<main><h1>Home</h1></main>'),
            'about.html' => $document($header('index.html', 'about.html'), '<main><h1>About</h1></main>'),
            'team.html' => $document($header('index.html', 'about.html'), '<main><h1>Team</h1></main>'),
        ),
    ),
    'expected' => static function (TransformerResult $result, Closure $assert): void {
        $plan = $result->toWordPressSitePlanView()['wordpress_site_plan'];
        $shared = array_values(array_filter($plan['template_parts'] ?? array(), static fn (array $part): bool => in_array($part['placement']['kind'] ?? '', array('shared_shell', 'inline_shared_shell'), true)));
        $assert(array() !== $shared, 'The identical header is extracted as a shared template part.');
        $partMarkup = implode('', array_column($shared, 'canonical_block_markup'));
        $assert(str_contains($partMarkup, 'site-header') && str_contains($partMarkup, 'brand'), 'The shared part keeps the authored header classes.');

        $global = '';
        $route = '';
        foreach ($plan['assets'] ?? array() as $asset) {
            if ('css' !== ($asset['kind'] ?? null)) continue;
            $isGlobal = array(array('kind' => 'global')) === ($asset['scopes'] ?? null);
            if ($isGlobal) $global .= (string) ($asset['content'] ?? ''); else $route .= (string) ($asset['content'] ?? '');
        }
        $assert(str_contains($global, '.site-header{display:flex'), 'The authored header rule reaches a globally scoped stylesheet.');
        $assert(1 === preg_match('/\.site-header \.brand\{font-size:(?:28px|var\(--wp--preset--font-size--[a-z0-9-]+,28px\))/', $global), 'Descendant rules for header content reach the global stylesheet.');
        $assert(1 === preg_match('/@media \(max-width:700px\)\s*\{\s*\.site-header \.brand\{font-size:(?:20px|var\(--wp--preset--font-size--[a-z0-9-]+,20px\))\}\s*\}/', $global), 'Responsive header rules keep their media condition in the global stylesheet.');
        $assert(str_contains($global, '#site-chrome{position:sticky'), 'An authored id rule for the header reaches the global stylesheet.');
        $assert(! str_contains($global, '.route-grid'), 'Route-owned layout rules stay out of the global shared stylesheet.');
        $assert(! str_contains($global, '.container{'), 'A class the header shares with route content stays out of the global shared stylesheet.');
        $assert(str_contains($route, '.container{max-width:960px}'), 'A class the header shares with route content keeps its rule on the route stylesheet.');
        // In-place shared content retains the ancestor the author selector names.
        $assert(str_contains($global, '#site-root .site-header .brand{letter-spacing:2px}') && !str_contains($global, ':where(:has(> #site-chrome))'), 'In-place header ancestry needs no detached-context selector compensation: ' . substr($global, 0, 600));
        $assert(str_contains($route, '.route-grid'), 'Route-owned rules stay on their route stylesheet.');
    },
);

// Pages carry the same header rule in stylesheets with different media
// conditions. Identical projected text under different enqueue contracts is two
// assets, so their content-addressed targets must not collide.
$mediaDocument = static fn (string $media, string $main): string => '<!doctype html><html><head><style media="' . $media . '">.site-header{background:#eee}.route-grid{display:grid}</style></head><body>'
    . '<header id="site-chrome" class="site-header"><p class="brand">Acme</p><nav><a href="index.html">Home</a><a href="about.html">About</a></nav></header>'
    . '<div class="route-grid">' . $main . '</div></body></html>';

$cases['identical authored rules under distinct media'] = array(
    'input' => array(
        'entrypoint' => 'index.html',
        'files' => array(
            'index.html' => $mediaDocument('(min-width:768px)', '<main><h1>Home</h1></main>'),
            'about.html' => $mediaDocument('(max-width:767px)', '<main><h1>About</h1></main>'),
            'team.html' => $mediaDocument('(max-width:767px)', '<main><h1>Team</h1></main>'),
        ),
    ),
    'expected' => static function (TransformerResult $result, Closure $assert): void {
        $mediaResult = $result;
        $mediaPlan = $mediaResult->toWordPressSitePlanView()['wordpress_site_plan'] ?? null;
        $assert(is_array($mediaPlan) && array() !== ($mediaPlan['assets'] ?? array()), 'Identical header rules under different media compile without colliding targets: ' . json_encode(array_values(array_filter(array_column($mediaResult->toArray()['diagnostics'] ?? array(), 'message'), static fn ($m): bool => str_contains((string) $m, 'colliding')))));
        $mediaShared = array_values(array_filter($mediaPlan['assets'], static fn (array $asset): bool => str_contains((string) ($asset['target_path'] ?? ''), 'shared-chrome-') && 1 === preg_match('/\.site-header\{background:(?:var\(--wp--preset--color--[a-z0-9-]+,)?#eee\)?\}/', (string) ($asset['content'] ?? ''))));
        $assert(2 === count($mediaShared) && 2 === count(array_unique(array_column($mediaShared, 'target_path'))) && array('(max-width:767px)', '(min-width:768px)') === (static function (array $m): array { sort($m); return $m; })(array_map(static fn (array $a): string => (string) ($a['media'] ?? ''), $mediaShared)), 'Each media condition keeps its own shared stylesheet: ' . json_encode(array_map(static fn (array $a): array => array($a['target_path'] ?? null, $a['media'] ?? null), $mediaShared)));
    },
);

// The engine rewrites an ancestor id into an editor-parity compound; its
// positive hooks still identify the detached ancestor.
$reanchor = new ReflectionMethod(SharedChromeStylesheets::class, 'reanchoredDetachedContextSelector');
$context = array('class' => array(), 'id' => array('page-root' => true));

$selectors = array(
    'editor alias for detached ancestor' => array(':where(.blocks-engine-editor-anchor-page-root):not(#be-i-0) :where(.menu) .item', ':is(:where(.blocks-engine-editor-anchor-page-root):not(#be-i-0),:where(:has(> #site-chrome),:has(> .blocks-engine-editor-anchor-site-chrome))) :where(.menu) .item'),
    'unrelated ancestor' => array('.page-only .item', '.page-only .item'),
    'chrome root selector' => array('#site-chrome .item', '#site-chrome .item'),
    'source ID for detached ancestor' => array('#page-root .item', ':is(#page-root,:where(:has(> #site-chrome),:has(> .blocks-engine-editor-anchor-site-chrome))) .item'),
    'utility ancestor' => array('.wp-site-blocks .item', '.wp-site-blocks .item'),
);
foreach ($selectors as $name => [$selector, $expected]) {
    $cases[$name] = array(
        'input' => $selector,
        'options' => array($context, array('site-chrome')),
        'actual' => static fn (string $input, array $options): string => $reanchor->invoke(null, $input, ...$options),
        'expected' => $expected,
    );
}

// A navigation link keeps its classes only in its block comment. Its authored
// class still identifies header rules; an editor-anchor class stands for its id.
$cases['authored hooks from block attributes and HTML'] = array(
    'input' => '<!-- wp:group {"anchor":"top","className":"bar blocks-engine-editor-anchor-top wp-block-x"} --><div id="top" class="wp-block-group bar"><!-- wp:navigation-link {"className":"item has-x","label":"A","url":"/"} /--></div><!-- /wp:group -->',
    'actual' => (new ReflectionMethod(SharedChromeStylesheets::class, 'authoredChromeHooks'))->getClosure(null),
    'expected' => static function (array $hooks, Closure $assert): void {
        $assert(array('bar' => true, 'item' => true) == $hooks['class'] && array('top' => true) === $hooks['id'], 'Chrome hooks come from HTML and block attributes, without utility classes: ' . json_encode($hooks));
    },
);

// A responsive capture (for example of a Wix site) ships a desktop and a mobile
// document per page and scopes the mobile rules by the mobile root. Once the
// footer is hoisted out of `#masterPage` into a template part, the mobile rule
// that gave it its containing block must be re-anchored the same way as the
// desktop rule. Otherwise the footer's absolute background layer resolves
// against the viewport and covers the whole phone page.
$variantTree = static fn (string $title, string $variant): string => '<div id="SITE_CONTAINER"><div id="masterPage" class="mesh-layout">'
    . '<header id="SITE_HEADER" class="site-head"><nav><a href="/index.html">Home</a><a href="/about/index.html">About</a></nav></header>'
    . '<main id="PAGES_CONTAINER"><h1>' . $title . ' ' . $variant . '</h1><p>Body ' . $title . '</p></main>'
    . '<footer id="SITE_FOOTER" class="site-foot"><div class="foot-layer"></div><p>Homeowners Association</p></footer>'
    . '</div></div>';
$variantPage = static fn (string $title): string => '<!doctype html><html><head>'
    . '<link rel="stylesheet" href="/desktop.css" media="(min-width:768px)">'
    . '<link rel="stylesheet" href="/mobile.css" media="(max-width:767px)">'
    . '<style>.data-blocks-engine-capture-mobile-document{display:none}@media (max-width:767px){.data-blocks-engine-capture-desktop-document{display:none}.data-blocks-engine-capture-mobile-document{display:contents}}</style>'
    . '</head><body><div class="data-blocks-engine-capture-desktop-document">' . $variantTree($title, 'desktop') . '</div><div class="data-blocks-engine-capture-mobile-document">' . $variantTree($title, 'mobile') . '</div></body></html>';

$cases['detached footer ancestry in both viewport variants'] = array(
    'input' => array(
        'schema' => ArtifactCompiler::INPUT_SCHEMA,
        'entrypoint' => 'website/index.html',
        'files' => array(
            array('path' => 'website/index.html', 'content' => $variantPage('Home')),
            array('path' => 'website/about/index.html', 'content' => $variantPage('About')),
            array('path' => 'website/team/index.html', 'content' => $variantPage('Team')),
            array('path' => 'website/desktop.css', 'content' => '#masterPage.mesh-layout #SITE_FOOTER{position:relative}.foot-layer{position:absolute;inset:0}'),
            array('path' => 'website/mobile.css', 'content' => ':where(.data-blocks-engine-capture-mobile-document) #masterPage.mesh-layout #SITE_FOOTER{position:relative}:where(.data-blocks-engine-capture-mobile-document) .foot-layer{position:absolute;inset:0}'),
        ),
    ),
    'expected' => static function (TransformerResult $result, Closure $assert): void {
        $variantPlan = $result->toArray()['source_reports']['wordpress_site_plan'];
        $variantFooter = array_values(array_filter($variantPlan['template_parts'] ?? array(), static fn (array $part): bool => 'footer' === ($part['area'] ?? null)))[0] ?? array();
        $assert('shared_shell' === ($variantFooter['placement']['kind'] ?? null), 'The variant footer is hoisted into a detached shared part.');
        $variantChrome = static function (string $media) use ($variantPlan): string {
            $css = '';
            foreach ($variantPlan['assets'] ?? array() as $asset) {
                if ('css' === ($asset['kind'] ?? null) && str_contains((string) ($asset['target_path'] ?? ''), 'shared-chrome-') && $media === (string) ($asset['media'] ?? '')) $css .= (string) ($asset['content'] ?? '');
            }
            return $css;
        };
        $desktopChrome = $variantChrome('(min-width:768px)');
        $mobileChrome = $variantChrome('(max-width:767px)');
        $assert(str_contains($desktopChrome, ':is(#masterPage.mesh-layout,:where(:has(> #SITE_FOOTER),'), 'The desktop footer rule is re-anchored onto the part wrapper as before: ' . $desktopChrome);
        // An id may also be widened to its suffixed mobile copy (`:is(#x,#x--data-blocks-engine-capture-mobile)`).
        $variantId = static fn (string $id): string => '(?:#' . $id . '|:is\(#' . $id . ',#' . $id . '--data-blocks-engine-capture-mobile\))';
        $assert(1 === preg_match('/:is\(:where\(\.data-blocks-engine-capture-mobile-document\) ' . $variantId('masterPage') . '\.mesh-layout,:where\(\.data-blocks-engine-capture-mobile-document:has\(> ' . $variantId('SITE_FOOTER') . '\),[^{]*\) ' . $variantId('SITE_FOOTER') . '\{position:relative\}/', $mobileChrome), 'The mobile-scoped footer rule is re-anchored onto the part wrapper and keeps its variant scope: ' . $mobileChrome);
        $assert(!str_contains(preg_replace('/:where\(\.data-blocks-engine-capture-mobile-document[^)]*\)|\.data-blocks-engine-capture-mobile-document/', '', $mobileChrome) ?? '', ':where(:has(> #SITE_FOOTER)'), 'The mobile wrapper arm never matches the desktop copy of the footer.');
    },
);

$cases['child combinator is not a device scope prefix'] = array(
    'input' => '.data-blocks-engine-capture-mobile-document > #masterPage #SITE_FOOTER',
    'options' => array(array('class' => array(), 'id' => array('masterPage' => true)), array('SITE_FOOTER')),
    'actual' => static fn (string $input, array $options): bool => str_contains($reanchor->invoke(null, $input, ...$options), $input),
    'expected' => true,
);

// Issue #3054: a shared header logo carries a base and a responsive width
// utility; route B's content also uses the responsive one. Whatever projection
// does, on every route the enqueued stylesheets in order must still put the
// responsive rule after the base rule, so the logo is 3rem wide at >=640px.
$cascadeCss = '.w-9{width:2.25rem}.h-9{height:2.25rem}@media (min-width:640px){.sm\:w-12{width:3rem}.sm\:h-12{height:3rem}}.logo{background:#123}';
$cascadeHeader = '<header><a href="index.html"><div class="logo w-9 h-9 sm:w-12 sm:h-12"></div>Brand</a><nav><a href="index.html">Home</a><a href="b.html">B</a></nav></header>';
$cascadeDocument = static fn (string $main): string => '<!doctype html><html><head><style>' . $cascadeCss . '</style></head><body>' . $cascadeHeader . '<main>' . $main . '</main></body></html>';

$cases['base and responsive logo width enqueue order'] = array(
    'input' => array(
        'entrypoint' => 'index.html',
        'files' => array(
            'index.html' => $cascadeDocument('<h1>Home</h1><p>Body A</p>'),
            'b.html' => $cascadeDocument('<div class="sm:w-12"></div><p>Body B</p>'),
        ),
    ),
    'expected' => static function (TransformerResult $result, Closure $assert) use ($orderedCss): void {
        $cascadePlan = $result->toWordPressSitePlanView()['wordpress_site_plan'];
        $assert(array() !== array_filter($cascadePlan['template_parts'] ?? array(), static fn (array $part): bool => 'shared_shell' === ($part['placement']['kind'] ?? null) && str_contains((string) ($part['canonical_block_markup'] ?? ''), 'sm:w-12')), 'The header with the logo is a shared template part.');
        foreach (array('index.html', 'b.html') as $route) {
            $enqueued = $orderedCss($cascadePlan, $route);
            $effective = implode("\n", $enqueued);
            $base = strrpos($effective, '.w-9{');
            $responsive = strrpos($effective, '.sm\:w-12{');
            $assert(false !== $base && false !== $responsive && $responsive > $base, 'On ' . $route . ' the responsive logo width follows its base width in enqueue order: ' . json_encode($enqueued));
        }
    },
);

// Scopes alone do not prove publication: read the generated bootstrap. Each
// route block lists its stylesheet files in enqueue order; lines outside route
// blocks are route-independent ("true") or the no-route fallback.
$enqueues = static function (array $plan): array {
    $bootstrap = (string) (array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data'] ?? '');
    $frontend = (string) strstr(\Automattic\BlocksEngine\PhpTransformer\Tests\Support\BootstrapStyles::expand($bootstrap), "add_action( 'wp_enqueue_scripts'");
    $frontend = substr($frontend, 0, (int) strpos($frontend, '}, 1 );'));
    preg_match_all('/^    if \( (.+?) \) \{\n((?:        [^\n]+\n)+)    \}$/m', $frontend, $blocks, PREG_SET_ORDER);
    $routes = array();
    foreach ($blocks as $block) {
        preg_match_all("/wp_enqueue_style\\( '[^']+', get_theme_file_uri\\( '([^']+)' \\)/", $block[2], $calls);
        $routes[$block[1]] = $calls[1];
    }
    preg_match_all("/^    if \\( (.+?) \\) wp_enqueue_style\\( '[^']+', get_theme_file_uri\\( '([^']+)' \\)/m", $frontend, $lines, PREG_SET_ORDER);
    $global = array();
    foreach ($lines as $line) $global[$line[1]][] = $line[2];
    $registries = array();
    foreach (array('styles', 'scopes', 'replay') as $name) {
        $registries[$name] = \Automattic\BlocksEngine\PhpTransformer\Tests\Support\BootstrapStyles::registry($bootstrap, 'blocks_engine_presentation_' . $name);
    }
    $editor = array();
    foreach ($registries['replay'] as $entry) {
        $style = $registries['styles'][$entry[0]];
        $style['scopes'] = array($registries['scopes'][$entry[1]]);
        $style['fallback'] = $entry[4];
        $editor[] = $style;
    }
    return array('routes' => $routes, 'global' => $global, 'editor' => $editor);
};

// The header's layout lives behind an attribute selector, so conversion rewrites
// it into a generated, document-namespaced class. The declaration is inline on
// every page, which makes each copy page-scoped.
$css = '[data-chrome=grid]{display:grid;grid-template-columns:200px 1fr;height:120px}.route-grid{display:grid;grid-template-columns:1fr 1fr}@media (max-width:700px){.route-grid{grid-template-columns:1fr}}';
$header = static function (string $home, string $about): string {
    return '<header id="site-chrome" class="site-header" data-chrome="grid">'
        . '<nav><a href="' . $home . '">Home</a><a href="' . $about . '">About</a></nav>'
        . '</header>';
};
$document = static function (string $header, string $main) use ($css): string {
    return '<!doctype html><html><head><style>' . $css . '</style><link rel="stylesheet" href="route.css"></head><body>'
        . '<div id="site-root"><div id="masterPage">' . $header
        . '<div id="PAGES_CONTAINER"><div class="route-grid">' . $main . '<p class="route-only">Route</p></div></div></div></div>'
        . '</body></html>';
};

$cases['scopes, publication and collision validation for inline chrome'] = array(
    'input' => array(
        'entrypoint' => 'index.html',
        'files' => array(
            'index.html' => $document($header('index.html', 'guides/about.html'), '<main id="content"><h1>Home</h1></main>'),
            'guides/about.html' => $document($header('../index.html', 'about.html'), '<main id="content"><h1>About</h1></main>'),
            'guides/team.html' => $document($header('../index.html', 'about.html'), '<main id="content"><h1>Team</h1></main>'),
            'route.css' => array('path' => 'route.css', 'kind' => 'css', 'content' => '.route-only{color:#123456}'),
        ),
    ),
    'expected' => static function (TransformerResult $result, Closure $assert) use ($enqueues): void {
        $plan = $result->toArray()['source_reports']['wordpress_site_plan'];
        $shared = array_values(array_filter(
            $plan['template_parts'],
            static fn (array $part): bool => in_array($part['placement']['kind'] ?? '', array('shared_shell', 'inline_shared_shell'), true)
        ));
        $assert(array() !== $shared, 'The identical header across pages is extracted as a shared template part.');

        $classes = array();
        foreach ($shared as $part) {
            preg_match_all('/blocks-engine-[a-z-]+-[0-9a-f]{12}-\d+/', (string) $part['canonical_block_markup'], $matches);
            foreach ($matches[0] as $class) {
                $classes[$class] = true;
            }
        }
        $assert(array() !== $classes, 'Shared chrome markup carries generated, document-namespaced classes.');

        $globalCount = 0;
        $globalCss = '';
        $routeScoped = false;
        $routeMediaScoped = false;
        foreach ($plan['assets'] as $asset) {
            if ('css' !== ($asset['kind'] ?? null)) {
                continue;
            }
            $content = (string) ($asset['content'] ?? '');
            if (str_contains($content, '.route-only')) {
                foreach ($asset['scopes'] ?? array() as $scope) if ('global' !== ($scope['kind'] ?? null)) $routeScoped = true;
            }
            if (str_contains($content, '.route-grid') && str_contains($content, '@media (max-width:700px)')) {
                foreach ($asset['scopes'] ?? array() as $scope) if ('global' !== ($scope['kind'] ?? null)) $routeMediaScoped = true;
            }
            $defines = false;
            foreach (array_keys($classes) as $class) {
                if (str_contains($content, '.' . $class)) {
                    $defines = true;
                    break;
                }
            }
            if (! $defines) {
                continue;
            }
            $isGlobal = false;
            foreach ($asset['scopes'] ?? array() as $scope) {
                if ('global' === ($scope['kind'] ?? null)) $isGlobal = true;
            }
            if ($isGlobal) {
                ++$globalCount;
                $globalCss .= $content;
                continue;
            }
        }

        // Shared chrome receives a global projection, while route-owned source rules
        // remain page-scoped and therefore cannot leak into unrelated routes.
        $assert(0 < $globalCount, 'Shared chrome receives a global projected stylesheet.');
        $assert(!str_contains($globalCss, '.route-grid'), 'The global shared projection contains no route-owned layout rule.');
        $assert($routeScoped, 'Route-only CSS retains non-global applicability.');

        // Landmark lowering can also project engine geometry support. This contract
        // checks the authored inline stylesheet and its cascade placement, not support CSS.
        $sharedTarget = (string) (array_values(array_filter($plan['assets'], static fn(array $asset): bool => 'inline-style' === ($asset['source'] ?? '') && 1 === preg_match('~/shared-chrome-[a-f0-9]{16}\.css$~', $asset['target_path'])))[0]['target_path'] ?? '');
        $assert('' !== $sharedTarget, 'The first fixture projects one shared-chrome stylesheet.');
        $published = $enqueues($plan);
        $frontCondition = 'is_front_page()';
        // Page routes match reconciliation identity first, with the canonical route
        // path as fallback; locate each block by that route comparison.
        $routeCondition = static fn(string $route): string => (string) (array_values(array_filter(array_keys($published['routes']), static fn(string $condition): bool => str_contains($condition, "'" . $route . "' === \$blocks_engine_page_uri")))[0] ?? $route);
        $aboutCondition = $routeCondition('guides/about');
        $teamCondition = $routeCondition('guides/team');
        foreach (array($frontCondition, $aboutCondition, $teamCondition) as $condition) {
            $assert(1 === count(array_keys($published['routes'][$condition] ?? array(), $sharedTarget, true)), 'Every route publishes the shared chrome stylesheet exactly once: ' . $condition . ' ' . json_encode($published['routes'][$condition] ?? null));
        }
        $assert(count($published['routes']) === count(array_filter($published['routes'], static fn(array $files): bool => in_array($sharedTarget, $files, true))), 'No route block omits the shared chrome stylesheet, including generated hierarchy routes.');
        $assert(in_array($sharedTarget, $published['global']['! $blocks_engine_route_styles'] ?? array(), true), 'WordPress-native routes no document owns load the shared chrome from the fallback. They also load the stylesheets of the page that authored the generic page frame.');
        // Cascade: the shared rules follow the route's own contributing <style>, and a
        // later authored stylesheet still follows them, as in the flat parent order.
        $inlineTargets = array();
        foreach ($plan['assets'] as $asset) foreach ($asset['inline_references'] ?? array() as $reference) $inlineTargets[$reference['source_path']] = $asset['target_path'];
        $assert(array($inlineTargets['index.html'], $sharedTarget, 'assets/route.css') === $published['routes'][$frontCondition], 'The front page keeps inline origin, shared chrome, then its later link: ' . json_encode($published['routes'][$frontCondition]));
        $assert(array($inlineTargets['guides/about.html'], $sharedTarget) === $published['routes'][$aboutCondition], 'A non-front route places shared chrome after its own contributing inline stylesheet: ' . json_encode($published['routes'][$aboutCondition]));
        $assert(1 === count(array_filter($plan['writes'], static fn(array $write): bool => ($write['target_path'] ?? null) === $sharedTarget)), 'The shared chrome resource is written once however many routes publish it.');
        $editorSharedScopes = array();
        foreach ($published['editor'] as $style) if ($sharedTarget === $style['target_path']) $editorSharedScopes[] = !empty($style['fallback']) ? 'fallback' : (string) ($style['scopes'][0]['source_path'] ?? $style['scopes'][0]['kind']);
        foreach (array('index.html', 'guides/about.html', 'guides/team.html', 'fallback') as $editorScope) $assert(in_array($editorScope, $editorSharedScopes, true), 'Editor canvases keep the shared chrome stylesheet for ' . $editorScope . ': ' . json_encode($editorSharedScopes));

        $generatedClass = array_key_first($classes);
        $classToken = is_string($generatedClass) ? ltrim($generatedClass, '.') : '';
        $classPattern = '/' . CssIdent::classSelectorRegex($classToken) . '(?![\w-])/';
        $assert(1 === preg_match($classPattern, '.' . $classToken . '0,.' . $classToken . ':is(.x)'), 'Generated class matching respects CSS identifier boundaries and selector lists.');
        $assert(0 === preg_match($classPattern, '.' . $classToken . '0'), 'A generated class does not match its prefix sibling.');
        $assert($routeMediaScoped, 'Route media rules retain their non-global cascade boundary.');

        $collidingPlan = $plan;
        // Collide the authored route stylesheet onto an earlier asset's target: both
        // source paths are short enough to be named within the bounded diagnostic.
        $routeAsset = (int) array_search('route.css', array_column($collidingPlan['assets'], 'source_path'), true);
        $collided = 0;
        while ($collided < $routeAsset && 60 < strlen((string) $collidingPlan['assets'][$collided]['source_path'])) ++$collided;
        $routeToken = (int) array_search('route.css', array_column($collidingPlan['reference_tokens'], 'source_path'), true);
        $assert($collided < $routeAsset, 'The route stylesheet is a separate plan asset after a short-named asset.');
        $collidingPlan['assets'][$routeAsset]['target_path'] = $collidingPlan['assets'][$collided]['target_path'];
        $collidingPlan['assets'][$routeAsset]['token'] = $collidingPlan['assets'][$collided]['token'];
        $collidingPlan['assets'][$routeAsset]['reconciliation_identity'] = WordPressSitePlan::identity('asset', (string) $collidingPlan['assets'][$routeAsset]['source_path'], (string) $collidingPlan['assets'][$routeAsset]['target_path']);
        $collidingPlan['reference_tokens'][$routeToken]['target_path'] = $collidingPlan['assets'][$collided]['target_path'];
        $collidingPlan['reference_tokens'][$routeToken]['token'] = $collidingPlan['assets'][$collided]['token'];
        $collisionMessage = '';
        try {
            WordPressSitePlan::assertValid($collidingPlan);
        } catch (InvalidArgumentException $exception) {
            $collisionMessage = $exception->getMessage();
        }
        $assert(str_contains($collisionMessage, 'colliding asset targets') && str_contains($collisionMessage, (string) $collidingPlan['assets'][$collided]['target_path']) && str_contains($collisionMessage, (string) $collidingPlan['assets'][$collided]['source_path']) && str_contains($collisionMessage, (string) $collidingPlan['assets'][$routeAsset]['source_path']), 'A genuine asset-target collision names the target and both sources: ' . $collisionMessage);
        $assert(strlen($collisionMessage) <= 256, 'The collision diagnostic stays bounded.');
    },
);

$cases['unparseable selector lists are retained'] = array(
    'input' => array(
        'entrypoint' => 'index.html',
        'files' => array(
            'index.html' => '<html><head><style>[data-chrome=grid]{display:flex}.valid,.broken[foo=bar baz]{color:red}</style></head><body><header data-chrome="grid"><nav>Brand</nav></header><main>Home</main></body></html>',
            'about.html' => '<html><head><style>[data-chrome=grid]{display:flex}.valid,.broken[foo=bar baz]{color:red}</style></head><body><header data-chrome="grid"><nav>Brand</nav></header><main>About</main></body></html>',
        ),
    ),
    'expected' => static function (TransformerResult $result, Closure $assert): void {
        $malformed = $result->toArray()['source_reports']['wordpress_site_plan'] ?? array();
        $malformedGlobal = implode('\n', array_map(static fn(array $asset): string => (string) ($asset['content'] ?? ''), array_filter($malformed['assets'] ?? array(), static fn(array $asset): bool => 'css' === ($asset['kind'] ?? null) && 'global' === ($asset['scopes'][0]['kind'] ?? null))));
        $malformedRoute = implode('\n', array_map(static fn(array $asset): string => (string) ($asset['content'] ?? ''), array_filter($malformed['assets'] ?? array(), static fn(array $asset): bool => 'css' === ($asset['kind'] ?? null) && 'global' !== ($asset['scopes'][0]['kind'] ?? null))));
        $assert(!str_contains($malformedGlobal, '.broken') && str_contains($malformedRoute, '.broken'), 'Unparseable selector lists remain on the route asset instead of being dropped or promoted.');
    },
);

// A shared chrome rule from a linked stylesheet in a subdirectory keeps its
// relative url() resolvable after projection into the generated global
// stylesheet, whose synthetic identity is not the rule's source location.
$linkedDocument = static fn(string $header, string $main): string => '<!doctype html><html><head><link rel="stylesheet" href="/css/chrome.css"></head><body>'
    . '<div id="site-root"><div id="masterPage">' . $header
    . '<div id="PAGES_CONTAINER"><div class="route-grid">' . $main . '</div></div></div></div></body></html>';

$cases['linked stylesheet relative URL tokenization'] = array(
    'input' => array(
        'entrypoint' => 'index.html',
        'files' => array(
            'index.html' => $linkedDocument($header('index.html', 'guides/about.html'), '<main id="content"><h1>Home</h1></main>'),
            'guides/about.html' => $linkedDocument($header('../index.html', 'about.html'), '<main id="content"><h1>About</h1></main>'),
            'guides/team.html' => $linkedDocument($header('../index.html', 'about.html'), '<main id="content"><h1>Team</h1></main>'),
            'css/chrome.css' => array('path' => 'css/chrome.css', 'kind' => 'css', 'content' => '[data-chrome=grid]{display:grid;grid-template-columns:200px 1fr;height:120px;background-image:url(../img/texture.png)}'),
            'img/texture.png' => array('path' => 'img/texture.png', 'kind' => 'image', 'mime_type' => 'image/png', 'content_base64' => base64_encode("\x89PNG\r\n\x1a\n")),
        ),
    ),
    'expected' => static function (TransformerResult $result, Closure $assert): void {
        $linked = $result->toArray();
        $linkedPlan = $linked['source_reports']['wordpress_site_plan'] ?? array();
        $assert('failed' !== ($linked['status'] ?? null), 'A linked shared chrome stylesheet with a relative url() compiles: ' . json_encode(array_values(array_filter($linked['diagnostics'] ?? array(), static fn(array $d): bool => 'unresolved_local_browser_reference' === ($d['reason'] ?? null)))));
        $sharedWrites = array_values(array_filter($linkedPlan['writes'] ?? array(), static fn(array $write): bool => str_contains((string) ($write['target_path'] ?? ''), 'shared-chrome-') && str_contains((string) ($write['payload']['data'] ?? ''), 'background-image')));
        $assert(array() !== $sharedWrites, 'The linked shared chrome rule is projected into a generated shared stylesheet.');
        foreach ($sharedWrites as $write) {
            $payload = (string) ($write['payload']['data'] ?? '');
            $assert(1 === preg_match('/background-image:url\(\{\{wordpress-site-plan:asset:asset-[a-f0-9]{16}\}\}\)/', $payload) && !str_contains($payload, 'texture.png'), 'The projected shared stylesheet tokenizes its url() reference instead of shipping a raw local path.');
        }
        foreach ($linkedPlan['assets'] ?? array() as $asset) {
            $assert(!array_key_exists('reference_origin', $asset), 'Reference origins are write-time transport, not part of the plan asset contract.');
        }
    },
);

// A generated class named only inside :not() excludes that element; the rule
// still styles the page's own content and must keep its source cascade order.
$matcher = (new ReflectionMethod(SharedChromeStylesheets::class, 'generatedClassMatcher'))->invoke(null, array('blocks-engine-control-abc-6' => true));
$exclusion = new ReflectionMethod(SharedChromeStylesheets::class, 'selectorTargetsGeneratedClass');
// One compiled matcher answers for every class it was built from, including
// classes that share a prefix, need CSS escaping, or are rich-text markers.
$many = array('nav-item' => true, 'nav-item-current' => true, '2col' => true, 'blocks-engine-richtext-ab12-3' => true);
for ($index = 0; $index < 450; ++$index) {
    $many['be-chrome-' . $index] = true;
}
$manyMatcher = (new ReflectionMethod(SharedChromeStylesheets::class, 'generatedClassMatcher'))->invoke(null, $many);
foreach (array(
    'A selector that only excludes a shared-chrome class stays page-owned.' => array('.text-sm:not(:where(.blocks-engine-control-abc-6))', $matcher, false),
    'A selector that targets a shared-chrome class is projected.' => array('.blocks-engine-control-abc-6 .text-sm:not(.x)', $matcher, true),
    'A class outside :not() still counts after an earlier :not().' => array(':not(.a) .blocks-engine-control-abc-6', $matcher, true),
    'A longer class sharing a prefix with another still matches.' => array('.menu .nav-item-current > a', $manyMatcher, true),
    'A class only prefixed by a chrome class is not a match.' => array('.menu .nav-item-currently', $manyMatcher, false),
    'A CSS-escaped chrome class matches.' => array('.\\32 col p', $manyMatcher, true),
    'Classes beyond the first alternation chunk match.' => array('p .be-chrome-449', $manyMatcher, true),
    'A rich-text marker attribute selector matches.' => array('mark[style*="--blocks-engine-richtext-marker:blocks-engine-richtext-ab12-3"]', $manyMatcher, true),
    'A selector naming no chrome class stays page-owned.' => array('.page-content p', $manyMatcher, false),
) as $name => [$selector, $matcher, $expected]) {
    $cases[$name] = array(
        'input' => $selector,
        'options' => $matcher,
        'actual' => $exclusion->getClosure(null),
        'expected' => $expected,
    );
}

// Two different stylesheets can project the same shared-chrome rules. The
// content-addressed target must be emitted once, with one token and one
// reconciliation identity, and relative url() must still resolve.
$splitChrome = '[data-chrome=grid]{display:grid;height:80px;background-image:url(../img/mark.png)}';
$splitHeader = static function (string $home, string $about): string {
    return '<header id="site-chrome" class="site-header" data-chrome="grid"><nav><a href="' . $home . '">Home</a><a href="' . $about . '">About</a></nav></header>';
};
$splitDocument = static function (string $headerHtml, string $main) use ($splitHeader): string {
    return '<!doctype html><html><head><link rel="stylesheet" href="css/home.css"><link rel="stylesheet" href="css/about.css"></head><body>'
        . '<div id="site-root"><div id="masterPage">' . $headerHtml
        . '<div id="PAGES_CONTAINER">' . $main . '</div></div></div></body></html>';
};

$cases['coalesced stylesheets keep one resource and last-link placement'] = array(
    'input' => array(
        'entrypoint' => 'index.html',
        'files' => array(
            'index.html' => $splitDocument($splitHeader('index.html', 'about.html'), '<main><h1 class="home-only">Home</h1></main>'),
            'about.html' => $splitDocument($splitHeader('index.html', 'about.html'), '<main><h1 class="about-only">About</h1></main>'),
            'team.html' => $splitDocument($splitHeader('index.html', 'about.html'), '<main><h1>Team</h1></main>'),
            'css/home.css' => array('path' => 'css/home.css', 'kind' => 'css', 'content' => $splitChrome . '.home-only{color:#111111}'),
            'css/about.css' => array('path' => 'css/about.css', 'kind' => 'css', 'content' => $splitChrome . '.about-only{color:#222222}'),
            'img/mark.png' => array('path' => 'img/mark.png', 'kind' => 'image', 'mime_type' => 'image/png', 'content_base64' => base64_encode("\x89PNG\r\n\x1a\n")),
        ),
    ),
    'expected' => static function (TransformerResult $result, Closure $assert) use ($enqueues): void {
        $split = $result->toArray();
        $splitPlan = $split['source_reports']['wordpress_site_plan'] ?? null;
        $splitDiagnostics = array_values(array_filter($split['diagnostics'] ?? array(), static fn(array $diagnostic): bool => 'wordpress_site_plan_not_self_contained' === ($diagnostic['code'] ?? null)));
        $assert(is_array($splitPlan), 'Identical shared-chrome projections from two stylesheets compile: ' . (string) ($splitDiagnostics[0]['message'] ?? $split['status'] ?? ''));
        $splitShared = array_values(array_filter($splitPlan['assets'] ?? array(), static fn(array $asset): bool => 'engine-support' !== ($asset['source'] ?? '') && str_contains((string) ($asset['target_path'] ?? ''), 'shared-chrome-') && !str_contains((string) ($asset['target_path'] ?? ''), 'shared-chrome-context')));
        $assert(1 === count($splitShared), 'Byte-identical shared-chrome projections are one asset, not a colliding pair.');
        $splitAsset = $splitShared[0];
        $assert(array(array('kind' => 'global')) === ($splitAsset['scopes'] ?? null), 'The coalesced shared-chrome asset stays globally scoped for every page.');
        $assert(1 === preg_match('/^css\/(?:home|about)(?:\.page-[a-f0-9]+)?\.css\.shared-chrome$/', (string) ($splitAsset['source_path'] ?? '')), 'The coalesced asset keeps one synthetic source identity from a contributing stylesheet: ' . (string) ($splitAsset['source_path'] ?? ''));
        $assert($splitAsset['token'] === 'asset-' . substr(hash('sha256', (string) $splitAsset['target_path']), 0, 16), 'The coalesced token is the content-addressed target, so every page reference agrees.');
        $assert($splitAsset['reconciliation_identity'] === WordPressSitePlan::identity('asset', (string) $splitAsset['source_path'], (string) $splitAsset['target_path']), 'The coalesced reconciliation identity matches the single emitted source and target.');
        $splitTokens = array_values(array_filter($splitPlan['reference_tokens'] ?? array(), static fn(array $token): bool => ($token['target_path'] ?? null) === ($splitAsset['target_path'] ?? null)));
        $assert(1 === count($splitTokens) && ($splitTokens[0]['token'] ?? null) === ($splitAsset['token'] ?? null) && ($splitTokens[0]['source_path'] ?? null) === ($splitAsset['source_path'] ?? null), 'Reference tokens declare the coalesced asset once, with the same token and source.');
        $splitRemainder = implode("\n", array_map(static fn(array $asset): string => (string) ($asset['content'] ?? ''), $splitPlan['assets'] ?? array()));
        $assert(str_contains($splitRemainder, '.home-only') && str_contains($splitRemainder, '.about-only'), 'Page-owned rules stay on their source stylesheets after the shared projection is coalesced.');
        $splitWrites = array_values(array_filter($splitPlan['writes'] ?? array(), static fn(array $write): bool => ($write['target_path'] ?? null) === ($splitAsset['target_path'] ?? null)));
        $assert(1 === count($splitWrites) && 1 === preg_match('/background-image:url\(\{\{wordpress-site-plan:asset:asset-[a-f0-9]{16}\}\}\)/', (string) ($splitWrites[0]['payload']['data'] ?? '')) && !str_contains((string) ($splitWrites[0]['payload']['data'] ?? ''), 'mark.png'), 'The single shared stylesheet still tokenizes url() against a contributing reference origin.');

        // Both links carry the coalesced rules, so on every route they take effect at
        // the later contributing link: the shared stylesheet follows it. A route
        // loads a source sheet's remainder only when it renders that remainder's
        // class: the team page renders neither page-owned heading.
        $splitPublished = $enqueues($splitPlan);
        $assert(3 === count($splitPublished['routes']), 'Each split-fixture document has one route block.');
        foreach ($splitPublished['routes'] as $condition => $files) {
            $own = str_contains($condition, 'is_front_page()') ? array('assets/css/home.css') : (str_contains($condition, "'about'") ? array('assets/css/about.css') : array());
            $assert(array_merge($own, array($splitAsset['target_path'])) === $files, 'A coalesced shared projection follows its last contributing link on ' . $condition . ': ' . json_encode($files));
        }
        $positions = array();
        foreach ($splitPlan['assets'] as $asset) foreach ($asset['stylesheet_instances'] ?? array() as $instance) $positions[] = $instance['source_path'] . "\0" . $instance['order'];
        $assert(count($positions) === count(array_unique($positions)), 'Placed projections renumber each document, so no two instances share a position.');
    },
);

$divergentClass = 'blocks-engine-control-abc123def456-1';
$divergentShared = '.' . $divergentClass . '{background-image:url(mark.png)}';
$divergentAsset = static function (string $path, string $extra) use ($divergentShared): array {
    $content = $divergentShared . $extra;
    return array('kind' => 'css', 'content' => $content, 'source_path' => $path, 'path' => $path, 'target_path' => 'assets/' . $path, 'source' => 'files', 'role' => 'stylesheet', 'mime_type' => 'text/css', 'stylesheet_target' => 'both', 'bytes' => strlen($content), 'hash' => hash('sha256', $content), 'content_hash' => hash('sha256', $content), 'token' => 'asset-0000000000000001', 'reconciliation_identity' => hash('sha256', $path));
};
$cases['equal CSS with divergent URL origins stays separate'] = array(
    'input' => array(
        $divergentAsset('css/home.css', '.home-only{color:#111111}'),
        $divergentAsset('nested/about.css', '.about-only{color:#222222}'),
    ),
    'options' => array(array('placement' => array('kind' => 'shared_shell'), 'canonical_block_markup' => '<div class="' . $divergentClass . '"></div>')),
    'actual' => static fn (array $assets, array $parts): int => count(array_filter(
        SharedChromeStylesheets::project($assets, $parts),
        static fn (array $asset): bool => str_contains((string) ($asset['target_path'] ?? ''), 'shared-chrome-')
    )),
    'expected' => 2,
);

$conflictChrome = '[data-chrome=grid]{display:grid;height:80px;background-image:url(mark.png)}';
$conflictHeader = '<header id="site-chrome" class="site-header" data-chrome="grid"><nav><a href="index.html">Home</a><a href="about.html">About</a></nav></header>';
$conflictDocument = static fn(string $main): string => '<!doctype html><html><head><link rel="stylesheet" href="css/home.css"><link rel="stylesheet" href="nested/about.css"></head><body><div id="site-root"><div id="masterPage">' . $conflictHeader . '<div id="PAGES_CONTAINER">' . $main . '</div></div></div></body></html>';
$conflictPng = base64_encode("\x89PNG\r\n\x1a\n");

$cases['divergent URL origins publish distinct collision-safe targets'] = array(
    'input' => array(
        'entrypoint' => 'index.html',
        'files' => array(
            'index.html' => $conflictDocument('<main><h1>Home</h1></main>'),
            'about.html' => $conflictDocument('<main><h1>About</h1></main>'),
            'team.html' => $conflictDocument('<main><h1>Team</h1></main>'),
            'css/home.css' => array('path' => 'css/home.css', 'kind' => 'css', 'content' => $conflictChrome . '.home-only{color:#111111}'),
            'nested/about.css' => array('path' => 'nested/about.css', 'kind' => 'css', 'content' => $conflictChrome . '.about-only{color:#222222}'),
            'css/mark.png' => array('path' => 'css/mark.png', 'kind' => 'image', 'mime_type' => 'image/png', 'content_base64' => $conflictPng),
            'nested/mark.png' => array('path' => 'nested/mark.png', 'kind' => 'image', 'mime_type' => 'image/png', 'content_base64' => $conflictPng),
        ),
    ),
    'expected' => static function (TransformerResult $result, Closure $assert): void {
        $conflict = $result->toArray();
        // Divergent url() origins make the same text two different payloads. The later
        // projection gets a deterministic suffixed target instead of failing the plan.
        $conflictPlan = $conflict['source_reports']['wordpress_site_plan'] ?? null;
        $assert('failed' !== ($conflict['status'] ?? null) && is_array($conflictPlan), 'Divergent shared-chrome url() origins no longer fail the plan.');
        WordPressSitePlan::assertValid($conflictPlan);
        $conflictShared = array_values(array_filter($conflictPlan['assets'], static fn(array $asset): bool => 'engine-support' !== ($asset['source'] ?? '') && 1 === preg_match('~^assets/css/shared-chrome-[a-f0-9]{16}(?:-2)?\.css$~', (string) $asset['target_path'])));
        $assert(2 === count($conflictShared) && $conflictShared[0]['target_path'] !== $conflictShared[1]['target_path'] && str_replace('-2.css', '.css', $conflictShared[1]['target_path']) === $conflictShared[0]['target_path'], 'The later divergent projection is written to the suffixed target.');
        $conflictWrites = array_column($conflictPlan['writes'], null, 'target_path');
        $conflictTokens = array_column($conflictPlan['reference_tokens'], 'token', 'source_path');
        foreach (array(0 => 'css/mark.png', 1 => 'nested/mark.png') as $index => $image) {
            $assert($conflictShared[$index]['token'] === 'asset-' . substr(hash('sha256', $conflictShared[$index]['target_path']), 0, 16), 'Each divergent projection has a token derived from its own target.');
            $assert(str_contains((string) ($conflictWrites[$conflictShared[$index]['target_path']]['payload']['data'] ?? ''), 'url({{wordpress-site-plan:asset:' . $conflictTokens[$image] . '}})'), "Each divergent projection resolves url() against its own origin ({$image}).");
        }
        $conflictFindings = array_values(array_filter($conflictPlan['diagnostics'], static fn(array $row): bool => 'wordpress_site_plan_colliding_asset_target' === ($row['code'] ?? null)));
        $assert(1 === count($conflictFindings) && 'warning' === $conflictFindings[0]['severity'] && 'asset' === $conflictFindings[0]['unit'] && 'colliding_asset_target' === $conflictFindings[0]['reason_code'] && $conflictShared[0]['target_path'] === $conflictFindings[0]['target_path'] && $conflictShared[1]['target_path'] === $conflictFindings[0]['resolved_target_path'] && str_starts_with($conflictFindings[0]['source_path'], 'nested/about') && str_starts_with($conflictFindings[0]['colliding_source_path'], 'css/home'), 'The suffixed target is reported as an asset-unit finding naming both sources.');
        $assert(in_array('wordpress_site_plan_colliding_asset_target', $conflictPlan['reporting']['diagnostic_codes'], true), 'The colliding-target finding is linked to plan reporting.');
    },
);

SharedChromeCases::run($cases);
