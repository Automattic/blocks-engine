<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$fixture = file_get_contents(dirname(__DIR__) . '/fixtures/page-edge-section-footer.html');
$cases = array(
    'after the sections' => array(str_replace('</p><footer><p>© 2026 Brand</p></footer></section>', '</p></section><footer><p>© 2026 Brand</p></footer>', $fixture), false, false),
    'two pages sharing a footer' => array($fixture, false, true),
    'main wrapper' => array('<main><div><header><p>Brand</p></header><h1>Hero</h1><footer><p>© 2026 Brand</p></footer></div></main>', false, false),
    'last section' => array($fixture, true, false),
    'article content' => array(str_replace('<h1>Hero</h1>', '<h1>Hero</h1><article><header><h2>Article title</h2></header><p>Article body</p></article>', $fixture), true, false),
);
foreach ($cases as $label => [$html, $keepsFooter, $twoPages]) {
    $files = array('index.html' => $html);
    if ($twoPages) $files['about.html'] = str_replace('Hero', 'Hero on the second page', $html);
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
    $plan = (new WordPressSitePlan())->fromResult($result);
    $parts = array_column($plan['template_parts'], null, 'area');
    $assert(count($files) === count($plan['pages']), "$label: all pages must survive");
    $assert(1 === count(array_filter($plan['template_parts'], static fn(array $part): bool => 'footer' === $part['area'])), "$label: expected exactly one footer part");
    $assert(1 === substr_count($parts['footer']['canonical_block_markup'], '© 2026 Brand'), "$label: footer part must contain one copy");
    $footerRef = '"slug":"' . $parts['footer']['slug'] . '"';
    $assert(isset($parts['header']), "$label: missing header part");
    foreach ($plan['templates'] as $template) {
        $markup = $template['canonical_block_markup'];
        $expected = $keepsFooter && 'front-page' === $template['slug'] ? 0 : 1;
        $assert(1 === substr_count($markup, '"slug":"' . $parts['header']['slug'] . '"'), "$label: {$template['slug']} must place the header");
        $assert($expected === substr_count($markup, $footerRef) && !str_contains($markup, '© 2026 Brand'), "$label: {$template['slug']} must place $expected footer parts and no inline footer");
    }
    foreach ($plan['pages'] as $page) {
        $markup = $page['canonical_block_markup'];
        $assert(!str_contains($markup, $footerRef), "$label: no footer part reference in post_content");
        $assert(($keepsFooter ? 1 : 0) === substr_count($markup, '© 2026 Brand'), "$label: wrong number of footers in post_content");
        if ($keepsFooter) $assert(1 === preg_match('/<section\b[^>]*\bid="b"[^>]*>(?:(?!<\/section>).)*<footer\b/s', $markup), "$label: footer must stay inside the closing section");
        $assert(str_contains($markup, 'Hero'), "$label: content must survive");
        if ('article content' === $label) $assert(str_contains($markup, 'Article title') && !str_contains($parts['header']['canonical_block_markup'], 'Article title'), 'Article header must stay content');
    }
    if (!in_array($label, array('main wrapper', 'after the sections'), true)) {
        $footer = $parts['footer']['canonical_block_markup'];
        $palette = array_column($plan['theme']['design_system']['palette'], 'color', 'slug');
        foreach (array('textColor' => '#eee', 'backgroundColor' => '#111') as $attribute => $color) {
            preg_match('/"' . $attribute . '":"([^"]+)"/', $footer, $match);
            $assert(isset($match[1], $palette[$match[1]]) && str_starts_with($palette[$match[1]], $color), "$label: footer must retain section $attribute through theme palette");
        }
    }
}
// Class-authored ancestor paint must survive detachment just like inline paint.
$classFixture = file_get_contents(dirname(__DIR__) . '/fixtures/page-edge-class-section-footer.html');
foreach (array(
    'class backdrop' => $classFixture,
    'inline backdrop' => str_replace('class="dark"', 'style="background:#1a1c1e;color:#f0f3f5"', $classFixture),
) as $label => $html) {
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
    $plan = (new WordPressSitePlan())->fromResult($result);
    $parts = array_column($plan['template_parts'], null, 'area');
    $footer = $parts['footer']['canonical_block_markup'] ?? '';
    preg_match('/<!-- wp:group (\{.*?\}) -->/', $footer, $match);
    $attrs = json_decode($match[1] ?? '{}', true);
    $assert('footer' === ($attrs['tagName'] ?? null) && str_contains($footer, '© 2026 Brand'), "$label: footer must survive as a template part group");
    $assert('base' === ($attrs['textColor'] ?? null), "$label: footer must keep the section text color: " . json_encode($attrs));
    $assert('contrast' === ($attrs['backgroundColor'] ?? null), "$label: footer must keep the section backdrop: " . json_encode($attrs));
}
// Empty trailing app containers must not send the footer down a colourless
// late-extraction path. Both source shapes must preserve the same paint.
$trailingFixture = file_get_contents(dirname(__DIR__) . '/fixtures/page-edge-empty-trailing-section-footer.html');
foreach (array(
    'empty trailing section' => $trailingFixture,
    'no trailing section' => str_replace('<section></section>', '', $trailingFixture),
    'nested empty trailing section' => str_replace('<section></section>', '<section aria-label="Notifications"><div> </div></section>', $trailingFixture),
) as $label => $html) {
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
    $plan = (new WordPressSitePlan())->fromResult($result);
    $parts = array_column($plan['template_parts'], null, 'area');
    $footer = $parts['footer']['canonical_block_markup'] ?? '';
    preg_match('/<!-- wp:group (\{.*?\}) -->/', $footer, $match);
    $attrs = json_decode($match[1] ?? '{}', true);
    $assert('footer' === ($attrs['tagName'] ?? null) && str_contains($footer, '© 2026'), "$label: footer must survive as a template part group");
    $assert('base' === ($attrs['textColor'] ?? null), "$label: footer must keep the section text color: " . json_encode($attrs));
    $assert('accent-1' === ($attrs['backgroundColor'] ?? null), "$label: footer must keep the section backdrop: " . json_encode($attrs));
}
fwrite(STDOUT, "Page-edge landmark shell tests passed\n");
