<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A text link that is a direct item of a flex or grid <div> (a breadcrumb's
// "Home") imports as a synthetic paragraph around the link the parent
// blockified (blocks-engine-synthetic-anchor-block-display). The paragraph
// was display:contents, so only the link had a box. In the editor that
// boxless paragraph is the RichText root: the editor makes links
// click-through, so a click on the text selected the group around it (under a
// contentOnly lock, the page's main group) and the text could not be edited.
// When the link states only text presentation, the paragraph can be the
// item's block box instead, with the link filling it, so it keeps a box that
// takes focus. A link that sizes, places or paints its own box keeps the
// transparent carrier, because a box around it would change the item.
$boxlessCss = ':where(p.blocks-engine-synthetic-paragraph:not(.blocks-engine-source-box-paragraph):has(>a)){display:contents}';
$focusableCss = ':where(p.blocks-engine-synthetic-anchor-block-display.blocks-engine-inline-anchor-carrier:has(>a:not([hidden]))){display:block}';
$crumbs = '<div class="crumbs"><a href="/">Home</a> <span aria-hidden="true">/</span> <span>Agenda</span></div><p>Body text.</p>';
$cases = array(
    'flex breadcrumb' => array('.crumbs{display:flex;gap:8px}', true),
    'decorated flex breadcrumb' => array('a{color:#165525;text-underline-offset:.23em}a:hover{text-decoration-thickness:2px}.crumbs{display:flex;gap:.55rem;align-items:center;font-size:.85rem}.crumbs a{font-weight:750;transition:color .2s}', true),
    'grid breadcrumb' => array('.crumbs{display:grid;grid-auto-flow:column}', true),
    'link with its own padding' => array('.crumbs{display:flex}.crumbs a{padding:4px 8px}', false),
    'link with a background at one viewport' => array('.crumbs{display:flex}@media (max-width:600px){.crumbs a{background:#eee}}', false),
    'link with a sibling margin' => array('.crumbs{display:flex}.crumbs>*+*{margin-left:4px}.crumbs>*{margin-right:2px}', false),
    'link with a flex size' => array('.crumbs{display:flex}.crumbs a{flex:1}', false),
    'universal box reset' => array('*{box-sizing:border-box;margin:0;padding:0;border:0}.crumbs{display:flex;gap:8px}', true),
    'link with a border' => array('*{border:0}.crumbs{display:flex}.crumbs a{border-bottom:1px solid}', false),
);
foreach ($cases as $name => [$css, $expected]) {
    $result = (new HtmlTransformer())->transform('<!doctype html><html><head><style>' . $css . '</style></head><body><main>' . $crumbs . '</main></body></html>')->toArray();
    $blocks = (string) ($result['serialized_blocks'] ?? '');
    if (1 !== preg_match('/<p class="([^"]*\bblocks-engine-synthetic-anchor-block-display\b[^"]*)"[^>]*><a href="\/">/', $blocks, $match)) {
        throw new RuntimeException($name . ': the link does not import as a blockified-link carrier: ' . $blocks);
    }
    $focusable = in_array('blocks-engine-inline-anchor-carrier', preg_split('/\s+/', $match[1]) ?: array(), true);
    if ($expected !== $focusable) {
        throw new RuntimeException($name . ': ' . ($expected ? 'the text link carrier has no focusable box' : 'a link that owns its box lost its transparent carrier') . ' (' . $match[1] . ')');
    }
    if ('pass' !== ($result['source_reports']['wp_block_validity']['status'] ?? '')) {
        throw new RuntimeException($name . ': the carrier is not editor-valid');
    }
    if (!$expected) continue;
    // Every rule is a zero-specificity :where(), so source order decides: the
    // block box follows the boxless default.
    $support = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', (array) ($result['assets'] ?? array())));
    $boxlessAt = strpos($support, $boxlessCss);
    $focusableAt = strpos($support, $focusableCss);
    if (false === $boxlessAt || false === $focusableAt || $focusableAt < $boxlessAt) {
        throw new RuntimeException($name . ': the focusable carrier box does not follow the boxless default: ' . $support);
    }
}
echo 'Blockified link carrier focus passed: ' . count($cases) . " cases\n";
