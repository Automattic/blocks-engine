<?php
declare(strict_types=1);

/**
 * A rule that selects a styled inline element names its `<mark>` twice, once
 * for each place the marker can end in the style attribute. A theme with many
 * formatted runs shipped that boundary with every run in every rule
 * (Automattic/blocks-engine#8416, theme_css_weight). The delivered sheets name
 * each carrier's style once, and still select exactly that carrier.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RichTextCarrierSelectors;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};
$page = static fn (string $title): string => '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="site.css"></head><body><main><h1>' . $title . '</h1>'
    . '<p class="tip">Call <span class="label">by phone</span> or <span class="label other">by mail</span> today</p></main></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'site.css' => '.tip .label{background:#000;color:#fff;padding:5px}.tip .other{letter-spacing:2px}',
    'index.html' => $page('Home'),
    'about.html' => $page('About'),
)))->toWordPressSitePlanView()['wordpress_site_plan'];

$markup = implode('', array_column(array_merge($plan['pages'], $plan['templates'], $plan['template_parts']), 'canonical_block_markup'));
$css = implode("\n", array_column(array_filter($plan['assets'], static fn (array $asset): bool => 'css' === $asset['kind']), 'content'));
preg_match_all('/--blocks-engine-richtext-marker:(blocks-engine-richtext-[a-f0-9]+-\d+)/', $markup, $carried);
$markers = array_values(array_unique($carried[1]));
$assert(array() !== $markers, 'The formatted runs are marked carriers.');
$selected = 0;
foreach ($markers as $marker) {
    $assert(!str_contains($css, 'mark[style$="--blocks-engine-richtext-marker:' . $marker . '"]'), 'A delivered rule names a carrier style once: ' . $css);
    $selected += substr_count($css, 'mark[style*="' . $marker . '"]');
}
$assert(0 < $selected, 'The delivered rule still selects the carrier: ' . $css);

// Where one marker begins another, the declaration boundary stays.
$pair = static fn (string $marker): string => 'mark[style*="--blocks-engine-richtext-marker:' . $marker . ';"],mark[style$="--blocks-engine-richtext-marker:' . $marker . '"]';
$short = 'blocks-engine-richtext-0d12244fb829-1';
$long = $short . '0';
$fold = static fn (string $css): string => RichTextCarrierSelectors::fold(array(array('kind' => 'css', 'content' => $css)), $short . ' ' . $long)[0]['content'];
$assert(':where(' . $pair($short) . ',mark[style*="' . $long . '"]) i{margin:0}' === $fold(':where(' . $pair($short) . ',' . $pair($long) . ') i{margin:0}'), 'A marker that begins another keeps both spellings.');
// Outside `:where()` a spelling counts toward specificity only as authored.
$assert($pair($long) . '{margin:0}' === $fold($pair($long) . '{margin:0}'), 'Arms outside :where() stay.');

// With products in the plan, live blocks can print a `<mark>` marker as a data
// attribute, but never the reverse: a marker emitted only as a data attribute
// keeps that spelling alone, and a `<mark>` marker keeps both.
$data = static fn (string $marker): string => '[data-blocks-engine-richtext-marker="' . $marker . '"]';
$mark = 'blocks-engine-richtext-1c23355fc93a-0';
$span = 'blocks-engine-richtext-2d34466ad04b-0';
$emitted = '<mark style="--blocks-engine-richtext-marker:' . $mark . '">a</mark><span data-blocks-engine-richtext-marker="' . $span . '">b</span>';
$store = RichTextCarrierSelectors::fold(array(array('kind' => 'css', 'content' => ':where(' . $pair($mark) . ',' . $data($mark) . ',' . $pair($span) . ',' . $data($span) . '){margin:0}')), $emitted, true)[0]['content'];
$assert(':where(mark[style*="' . $mark . '"],[data-blocks-engine-richtext-marker$="1c23355fc93a-0"],[data-blocks-engine-richtext-marker$="2d34466ad04b-0"]){margin:0}' === $store, 'A store names each carrier only as it can be printed: ' . $store);

fwrite(STDOUT, "richtext-carrier-delivered-spelling contract passed\n");
