<?php
declare(strict_types=1);

/**
 * A disclosure toggle whose icons come from a page-level sprite keeps those
 * symbols in its summary: the summary markup leaves the hidden sprite behind.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$html = '<svg style="display:none"><symbol viewBox="0 0 24 24" id="icon-add"><path d="M19 13h-6v6h-2v-6H5v-2h6V5h2v6h6v2z"></path></symbol></svg>'
    . '<main><div class="accordion-block"><div class="toggleLink" role="button" tabindex="0" aria-controls="facet-price" aria-expanded="false">'
    . '<h5>Price</h5><svg class="icon"><use xlink:href="#icon-add"></use></svg></div>'
    . '<div id="facet-price"><p>Range</p></div></div></main>';
$blocks = (new HtmlTransformer())->transform($html)->toArray()['serialized_blocks'];
preg_match('~<summary>.*?</summary>~s', $blocks, $summary);
if ( ! str_contains($blocks, '<!-- wp:details') || 1 !== preg_match('~<use xlink:href="#icon-add"></use><defs><symbol[^>]*id="icon-add"[^>]*><path d="M19 13h-6~', $summary[0] ?? '') ) {
    fwrite(STDERR, "FAIL: the disclosure summary carries the sprite symbol its icon uses\n" . ($summary[0] ?? $blocks) . "\n");
    exit(1);
}
echo "Disclosure sprite icon passed\n";
