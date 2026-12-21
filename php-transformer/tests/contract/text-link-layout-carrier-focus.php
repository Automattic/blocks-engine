<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A text-only link that is its own flex or grid item (a breadcrumb's "Home")
// folds into an inline layout carrier paragraph. The carrier is
// display:contents and so is the pushed-down link inside it, so the text is
// already laid out as an anonymous item of the parent. In the editor that
// boxless paragraph is the RichText root: it cannot take focus, and the
// editor makes links click-through, so a click on the text selects the parent
// group (or, under a contentOnly lock, the group around it) and the text cannot
// be selected or edited. When the link states nothing that changes its text's
// metrics, an inline box blockifies into the same item and lines up the same,
// so the carrier keeps a focusable inline box. Links whose own typography or
// display would differ from the paragraph's box keep the transparent carrier,
// as do carriers that hold anything but the link's text.
$carrierCss = ':where(p.blocks-engine-inline-layout-carrier){display:contents}';
$focusableCss = ':where(p.blocks-engine-inline-layout-carrier.blocks-engine-inline-anchor-carrier:not([style*=margin],[style*=padding],[style*=border])){display:inline}';
$crumbs = '<nav class="crumbs"><a href="/">Home</a><span>/</span><span>Agenda</span></nav><p>Body text.</p>';
$cases = array(
    'flex breadcrumb' => array('.crumbs{display:flex;gap:8px}', $crumbs, true),
    'decorated flex breadcrumb' => array('.crumbs{display:flex;gap:8px;font-size:.875rem}.crumbs a{text-decoration:underline;text-underline-offset:3px;color:#555}.crumbs a:hover{color:#a00}', $crumbs, true),
    'grid breadcrumb' => array('.crumbs{display:grid;grid-auto-flow:column}', $crumbs, true),
    'link with its own font size' => array('.crumbs{display:flex}.crumbs a{font-size:12px}', $crumbs, false),
    'link with a line height at one viewport' => array('.crumbs{display:flex}@media (max-width:600px){.crumbs a{line-height:2}}', $crumbs, false),
    'link with its own display' => array('.crumbs{display:flex}.crumbs a{display:inline-block}', $crumbs, false),
    'link around an element' => array('.crumbs{display:flex}', '<nav class="crumbs"><a href="/"><strong>Home</strong></a><span>/</span></nav><p>Body text.</p>', false),
);
foreach ($cases as $name => [$css, $body, $expected]) {
    $result = (new HtmlTransformer())->transform('<!doctype html><html><head><style>' . $css . '</style></head><body><main>' . $body . '</main></body></html>')->toArray();
    $blocks = (string) ($result['serialized_blocks'] ?? '');
    if (1 !== preg_match('/<p class="([^"]*\bblocks-engine-inline-layout-carrier\b[^"]*)"><a href="\/">/', $blocks, $match)) {
        throw new RuntimeException($name . ': the link does not fold into an inline layout carrier: ' . $blocks);
    }
    $focusable = in_array('blocks-engine-inline-anchor-carrier', preg_split('/\s+/', $match[1]), true);
    if ($expected !== $focusable) {
        throw new RuntimeException($name . ': ' . ($expected ? 'the text-only link carrier has no focusable inline box' : 'a link whose box would differ lost its transparent carrier') . ' (' . $match[1] . ')');
    }
    if ('pass' !== ($result['source_reports']['wp_block_validity']['status'] ?? '')) {
        throw new RuntimeException($name . ': the carrier is not editor-valid');
    }
    if (!$expected) continue;
    // Every rule is a zero-specificity :where(), so source order decides: the
    // inline box follows the boxless default. A carrier the block's own
    // controls styled is left to its inline-block box.
    $css = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', (array) ($result['assets'] ?? array())));
    $carrierAt = strpos($css, $carrierCss);
    $focusableAt = strpos($css, $focusableCss);
    if (false === $carrierAt || false === $focusableAt || $focusableAt < $carrierAt) {
        throw new RuntimeException($name . ': the focusable carrier box does not follow the boxless default: ' . $css);
    }
}
echo 'Text link layout carrier focus passed: ' . count($cases) . " cases\n";
