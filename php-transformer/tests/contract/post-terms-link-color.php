<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

$labels = '<span class="byline post-labels"><a rel="tag" href="/search/label/X">X</a></span>';
$document = static fn(string $body): string => '<!doctype html><html><head><title>Notes</title><link rel="stylesheet" href="/style.css"></head><body>' . $body . '</body></html>';
// Make the labels a standalone container on posts, but leave them inline
// in the archive. Repeated post chrome is needed to bind the native slot.
$plan = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array(
        array('path' => 'style.css', 'content' => 'a{color:#ddbd0c}.post-footer .post-labels{display:block}.Label li,.Label span.label-size,.byline.post-labels a{background-color:#000;border:1px solid #000;border-radius:15px;display:inline-block;margin:4px 4px 4px 0;padding:3px 8px}.Label a,.byline.post-labels a{color:#fff;font-size:10px}.post .post-footer a{font-size:12px}'),
        array('path' => 'index.html', 'content' => $document('<main><h1>Archive</h1><p>' . $labels . '</p></main>')),
        array('path' => 'archive.html', 'content' => $document('<main><h1>Another archive</h1><p>' . $labels . '</p></main>')),
        ...array_map(static function (int $day) use ($document, $labels): array {
            $title = 'Note ' . $day;
            $iso = sprintf('2026-12-%02dT12:00:00Z', $day);
            return array('path' => 'note-' . $day . '.html', 'metadata' => array('post_type' => 'post', 'declared_content' => array('published' => $iso, 'terms' => array('X'))), 'content' => $document('<article class="post"><header><h1 class="post-title">' . $title . '</h1><p class="post-meta"><time datetime="' . $iso . '">December ' . $day . ', 2026</time></p></header><div class="entry-content"><p>First paragraph of ' . $title . ' with an <a href="/other/">ordinary link</a>.</p><p>Second paragraph of ' . $title . '.</p></div><div class="post-footer"><div class="post-footer-line post-footer-line-2">' . $labels . '</div></div><p>End of article.</p></article>'));
        }, array(9, 16)),
    ),
))->toArray()['source_reports']['wordpress_site_plan'];

$pages = array_column($plan['pages'], null, 'source_path');
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$post = $pages['note-9.html'];
$markup = $templates[$post['route_template'] ?? 'single'];
if (!preg_match('/<!-- wp:post-terms (\{.*?\}) \/-->/', $markup, $match)) throw new RuntimeException('Fixture must compile the post labels to post-terms: ' . $markup);
$archive = $pages['index.html'];
$archiveMarkup = ($templates[$archive['route_template'] ?? 'front-page'] ?? '') . $archive['canonical_block_markup'];
if (str_contains($archiveMarkup, '<!-- wp:post-terms ') || !str_contains($archiveMarkup, 'rel="tag"')) throw new RuntimeException('Fixture must retain the archive label markup: ' . $archiveMarkup);

$attrs = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
$linkColor = $attrs['style']['elements']['link']['color']['text'] ?? null;
$theme = array();
foreach ($plan['writes'] as $write) {
    if ('theme.json' !== $write['target_path']) continue;
    $theme = json_decode($write['payload']['data'], true, 512, JSON_THROW_ON_ERROR);
}
$globalColor = $theme['styles']['elements']['link']['color']['text'] ?? null;
$palette = array_column($theme['settings']['color']['palette'] ?? array(), 'color', 'slug');
$resolvePreset = static fn(string $color): string => str_starts_with($color, 'var:preset|color|') ? 'var(--wp--preset--color--' . substr($color, strlen('var:preset|color|')) . ')' : $color;
$globalStyles = ':root{' . implode(';', array_map(static fn(string $slug, string $color): string => '--wp--preset--color--' . $slug . ':' . $color, array_keys($palette), $palette)) . '}';
if (null !== $globalColor) $globalStyles .= 'a:where(:not(.wp-element-button)){color:' . $resolvePreset($globalColor) . '}';
$css = '';
foreach ($plan['assets'] as $asset) {
    if ('css' !== $asset['kind'] || 'editor' === ($asset['stylesheet_target'] ?? '')) continue;
    foreach ($asset['scopes'] as $scope) {
        if ('global' !== $scope['kind'] && $post['source_path'] !== ($scope['source_path'] ?? null)) continue;
        $css .= "\n" . $asset['content'];
        break;
    }
}
// Render the relevant core/post-terms wrapper and link support, and evaluate
// the cascade with the actual route classes rather than scanning for #fff.
$classes = htmlspecialchars($attrs['className'] ?? '', ENT_QUOTES);
if (null !== $linkColor) {
    $classes .= ' wp-elements-probe';
    $globalStyles .= '.wp-elements-probe a:where(:not(.wp-element-button)){color:' . $resolvePreset($linkColor) . '}';
}
$root = htmlspecialchars($post['document_metadata']['root_attributes']['class'], ENT_QUOTES);
$rendered = str_replace(
    array($match[0], '<!-- wp:post-content /-->'),
    array('<div class="taxonomy-post_tag wp-block-post-terms ' . $classes . '"><a rel="tag" href="/tag/x/">X</a></div>', $post['canonical_block_markup']),
    $markup
);
$html = '<!doctype html><html class="' . $root . '"><head><style>' . $globalStyles . $css . '</style></head><body>' . $rendered
    . '<script>const label=getComputedStyle(document.querySelector(".wp-block-post-terms a"));document.body.dataset.labelColor=label.color;document.body.dataset.labelBox=label.fontSize+" "+label.paddingLeft;document.body.dataset.ordinaryColor=getComputedStyle(document.querySelector("a[href=\'/other/\']")).color;</script></body></html>';
$chrome = HeadlessChrome::find(true);
$base = tempnam(sys_get_temp_dir(), 'post-terms-color-');
$temp = $base . '.html';
unlink($base);
file_put_contents($temp, $html);
try {
    $output = (string) shell_exec(HeadlessChrome::command($chrome) . ' --dump-dom ' . escapeshellarg('file://' . $temp) . ' 2>/dev/null');
} finally {
    unlink($temp);
}
if (!str_contains($output, 'data-ordinary-color="rgb(221, 189, 12)"')) throw new RuntimeException('Expected gold on the ordinary link: ' . $output);
if (!str_contains($output, 'data-label-color="rgb(255, 255, 255)"')) throw new RuntimeException('Expected white on the post-terms link: ' . $output);
if (!str_contains($output, 'data-label-box="12px 8px"')) throw new RuntimeException('Expected the chip padding and the later, equally specific font size on the post-terms link: ' . $output);
fwrite(STDOUT, "Post terms link color contract passed\n");
