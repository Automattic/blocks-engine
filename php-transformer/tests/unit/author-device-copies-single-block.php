<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;

// One document ships a heading twice, a desktop copy and a mobile copy, and
// media queries show exactly one per width. The page must hold one editable
// core/heading, or editing it leaves the other width's copy stale.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$html = '<!doctype html><html><head><title>Home</title><style>'
    . '.desktop{display:none}@media (min-width:1024px){.desktop{display:block}.mobile{display:none}}'
    . '</style></head><body><main><section class="hero">'
    . '<div class="desktop"><h1>Sky High Safety First</h1></div>'
    . '<div class="mobile"><h1>Sky High Safety First</h1></div>'
    . '</section><p>Licensed drone photography.</p></main></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];
$markup = '';
array_walk_recursive($plan, static function ($value, $key) use (&$markup): void {
    if ('canonical_block_markup' === $key && is_string($value) && str_contains($value, 'Sky High')) $markup .= $value;
});
$assert('' !== $markup, 'The page compiles');
$copies = preg_match_all('/<!-- wp:heading\b[^>]*-->\s*<h1\b[^>]*>Sky High Safety First</', $markup);
$assert(1 === $copies, 'Device-gated copies of one heading lower to one core/heading, found ' . $copies . ': ' . $markup);

// Copies visible at the same width are repeated content, not device copies.
$repeated = str_replace(array('class="desktop"', 'class="mobile"'), array('class="card"', 'class="card"'), $html);
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $repeated)))->toArray()['source_reports']['wordpress_site_plan'];
$markup = '';
array_walk_recursive($plan, static function ($value, $key) use (&$markup): void {
    if ('canonical_block_markup' === $key && is_string($value) && str_contains($value, 'Sky High')) $markup .= $value;
});
$assert(2 === preg_match_all('/<!-- wp:heading\b[^>]*-->\s*<h1\b[^>]*>Sky High Safety First</', $markup), 'Visibly repeated headings stay two blocks');

// The kept copy is the one shown at rest, whichever comes first: the theme's
// heading font is read from an element's resting presentation.
$desktop = '<div class="desktop"><h1 class="display">Sky High Safety First</h1></div>';
$mobile = '<div class="mobile"><h1 class="display">Sky High Safety First</h1></div>';
foreach (array('mobile copy first' => $mobile . $desktop, 'desktop copy first' => $desktop . $mobile) as $order => $hero) {
    $html = '<!doctype html><html><head><title>Home</title><style>'
        . 'body{font-family:Lora,serif}h3{font-family:Oswald,sans-serif}'
        . '.display{font-family:"Abril Fatface",Georgia,serif;font-size:48px}'
        . '.desktop{display:none}@media (min-width:1024px){.desktop{display:block}.mobile{display:none}}'
        . '</style></head><body><main><h3>Studio</h3><section class="hero">' . $hero . '</section>'
        . '<p>Licensed drone photography for sites, roofs and events across the county.</p></main></body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];
    $markup = '';
    array_walk_recursive($plan, static function ($value, $key) use (&$markup): void {
        if ('canonical_block_markup' === $key && is_string($value) && str_contains($value, 'Sky High')) $markup .= $value;
    });
    $copies = preg_match_all('/<!-- wp:heading\b[^>]*-->\s*<h1\b[^>]*>Sky High Safety First</', $markup);
    $assert(1 === $copies, $order . ': device-gated copies lower to one core/heading, found ' . $copies . ': ' . $markup);
    $theme = json_decode(array_column($plan['writes'], null, 'target_path')['theme.json']['payload']['data'], true);
    $fonts = array_column($theme['settings']['typography']['fontFamilies'] ?? array(), 'name', 'slug');
    $assert('Abril Fatface' === ($fonts['heading'] ?? null), $order . ': the heading preset is the h1 font: ' . json_encode($fonts));
    $h1Font = $theme['styles']['elements']['h1']['typography']['fontFamily'] ?? null;
    $assert('var:preset|font-family|heading' === $h1Font, $order . ': Global Styles sets the h1 font, found ' . json_encode($h1Font));
}

// Content between the copies gives each its own place in the reading order,
// which one block cannot hold, so both stay where the source has them.
foreach (array('mobile copy first' => array($mobile, $desktop), 'desktop copy first' => array($desktop, $mobile)) as $order => $pair) {
    foreach (array('a paragraph' => '<p>Between text here.</p>', 'bare text' => 'Between text here.') as $kind => $between) {
        $html = '<!doctype html><html><head><title>Home</title><style>'
            . '.desktop{display:none}@media (min-width:1024px){.desktop{display:block}.mobile{display:none}}'
            . '</style></head><body><main><section class="hero">' . $pair[0] . $between . $pair[1] . '</section></main></body></html>';
        $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];
        $markup = '';
        array_walk_recursive($plan, static function ($value, $key) use (&$markup): void {
            if ('canonical_block_markup' === $key && is_string($value) && str_contains($value, 'Sky High')) $markup .= $value;
        });
        preg_match_all('/<h1\b[^>]*>Sky High Safety First<|Between text here\./', $markup, $matches);
        $sequence = array_map(static fn (string $match): string => str_starts_with($match, '<h1') ? 'heading' : 'text', $matches[0]);
        $assert(array('heading', 'text', 'heading') === $sequence, $order . ': copies around ' . $kind . ' stay in source order, found ' . implode(', ', $sequence) . ': ' . $markup);
    }
}

// Copies that differ only in where one breaks its line are one text: the block
// takes the break and hides it where the unbroken copy showed.
$html = '<!doctype html><html><head><title>Home</title><style>'
    . '.desktop{display:none}@media (min-width:1024px){.desktop{display:block}.mobile{display:none}}'
    . '</style></head><body><main><section><h1 class="mobile">Sky High Safety First</h1><h1 class="desktop">Sky High<br>Safety First</h1></section>'
    . '<p>Licensed drone photography.</p></main></body></html>';
$plan = json_encode((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'], JSON_UNESCAPED_SLASHES);
preg_match_all('/<h1\b[^>]*(be-device-copy-[0-9a-f]+)[^>]*>Sky High <br>Safety First</', $plan, $matches);
$assert(1 === count(array_unique($matches[1])) && 0 === preg_match('/>Sky High Safety First<\/h1/', $plan), 'Copies that differ by a line break lower to one broken heading');
$assert(str_contains($plan, '@media (max-width:1023.98px){.' . $matches[1][0] . ':not(#' . $matches[1][0] . ') br{display:none!important}}'), 'The break is hidden where the unbroken copy showed');

// An author hides the kept copy with `!important` from a heavier selector, in
// a stylesheet that loads after the carrier. The carrier must still win.
$html = '<!doctype html><html><head><title>Home</title><style>'
    . '.mobile{display:none}@media (max-width:767px){.hero h2.desktop{display:none!important}.mobile{display:block}}'
    . '</style></head><body><main><section class="hero"><h2 class="desktop">Sky High Safety First</h2><h2 class="mobile">Sky High Safety First</h2></section>'
    . '<p>Licensed drone photography.</p></main></body></html>';
$plan = json_encode((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'], JSON_UNESCAPED_SLASHES);
$assert(1 === preg_match('/(\.be-device-copy-[0-9a-f]+[^{} ]*)\{display:(?!none)[a-z]+!important/', $plan, $matches), 'The carrier shows the kept copy where only the dropped copy showed');
$weight = static fn (string $selector): array => array_values(CssSelectorMatcher::specificityCounts(CssSelectorMatcher::parse($selector)));
$assert($weight($matches[1]) > $weight('.hero h2.desktop'), 'The carrier outranks the important rule that hides the kept copy: ' . $matches[1]);
// Selector markers are recorded by node path. Dropping a copy renumbers the
// elements after it, and their attribute rules must still find them.
$html = '<!doctype html><html><head><title>Home</title><style>'
    . '.desktop{display:none}@media (min-width:1024px){.desktop{display:block}.mobile{display:none}}'
    . '.strip{overflow:hidden}[data-strip="second"]{height:96px!important}'
    . '</style></head><body><main><div class="mobile"><p>Sky High Safety First</p></div><div class="desktop"><p>Sky High Safety First</p></div>'
    . '<div class="strip" data-strip="first"><p>Roof surveys.</p></div><div class="strip" data-strip="second"><p>Tower inspections.</p></div></main></body></html>';
$plan = json_encode((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'], JSON_UNESCAPED_SLASHES);
$assert(1 === preg_match('/\.(blocks-engine-attribute-[a-f0-9]+-\d+)[^{}]*\{\s*height:\s*96px/', $plan, $matches), 'An attribute rule after a folded copy addresses its marker class');
$assert(1 === preg_match('/class=\\\\?"[^"]*\b' . $matches[1] . '\b[^"]*"><!-- wp:paragraph[^>]*--><p[^>]*>Tower inspections/', $plan), 'The element the attribute rule styles carries the marker');
$assert(0 === preg_match('/class=\\\\?"[^"]*\b' . $matches[1] . '\b[^"]*"><!-- wp:paragraph[^>]*--><p[^>]*>Roof surveys/', $plan), 'Its sibling does not');

// Some rules land on a box the block generates (an image, a caption, a button),
// which the carrier on the block cannot show again. A capture's device-only
// class goes with the fold; an author's hiding rule keeps both copies.
$slider = static fn (string $root, string $inner): string => '<div class="slider ' . $root . '">'
    . '<figure class="' . $inner . '"><img class="' . $inner . '" src="/harbour.png" alt="Harbour" width="400" height="500"><figcaption class="' . $inner . '">Boats at dawn</figcaption></figure>'
    . '<button type="button" class="' . $inner . '">Next boat</button></div>';
$captureDesktop = 'data-blocks-engine-capture-desktop-only';
$captureMobile = 'data-blocks-engine-capture-mobile-only';
foreach (array(
    'capture class on every element' => array($captureDesktop, $captureMobile, $captureDesktop, $captureMobile, 1),
    'author class on every element' => array('wide', 'narrow', 'wide', 'narrow', 2),
) as $case => [$desktopClass, $mobileClass, $desktopInner, $mobileInner, $expected]) {
    $html = '<!doctype html><html><head><title>Home</title><style>'
        . '@media (min-width:768px){.' . $mobileClass . '{display:none!important}}@media (max-width:767px){.' . $desktopClass . '{display:none!important}}'
        . '</style></head><body><main><h1>Harbour</h1><div class="gallery">' . $slider($desktopClass, $desktopInner) . $slider($mobileClass, $mobileInner) . '</div>'
        . '<p>Boats leave daily.</p></main></body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];
    $markup = '';
    array_walk_recursive($plan, static function ($value, $key) use (&$markup): void {
        if ('canonical_block_markup' === $key && is_string($value) && str_contains($value, 'Boats at dawn')) $markup .= $value;
    });
    foreach (array('<img ', '>Boats at dawn</figcaption>', '>Next boat<') as $content) {
        $assert($expected === substr_count($markup, $content), $case . ': expected ' . $expected . ' of ' . $content . ': ' . $markup);
    }
    if (1 !== $expected) continue;
    $assert(!str_contains($markup, $captureDesktop) && !str_contains($markup, $captureMobile), $case . ': the one copy keeps no device-only class: ' . $markup);
    // No rule may hide a class the surviving copy carries.
    preg_match_all('/([^{}]+)\{[^{}]*display:\s*none[^{}]*\}/', implode("\n", array_filter(array_map(static fn (array $write): string => str_ends_with($write['target_path'], '.css') ? (string) $write['payload']['data'] : '', $plan['writes']))), $hiding);
    preg_match_all('/\bblocks-engine-(?:control|semantic|attribute|richtext|tag)-[a-f0-9]+-\d+\b/', $markup, $markers);
    foreach (array_unique($markers[0]) as $marker) {
        $assert(!str_contains(implode("\n", $hiding[1]), $marker), $case . ': a rule still hides ' . $marker);
    }
}
echo "Author device copies single block passed\n";
