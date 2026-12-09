<?php
declare(strict_types=1);

/**
 * A `links` list whose anchors lay out a `<span>` and a `<small>` as grid
 * columns is a list of structured rows, not a menu: core/navigation would fold
 * both columns into one label. The anchors keep their children, and their text,
 * as their own layout items (#8231).
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$html = '<!DOCTYPE html><html><head><style>.links{list-style:none;padding:0;margin:0}.links a{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:12px;align-items:center}.links small{font-size:14px}</style></head><body>'
    . '<ul class="links"><li><a href="mailto:hello@example.com"><span>Email</span><small>hello@example.com</small></a></li>'
    . '<li><a href="https://www.behance.net/"><span>Behance</span><small>behance.net</small></a></li></ul></body></html>';
$serialized = (string) ((new HtmlTransformer())->transform($html, array( 'source' => 'website/contact.html' ))->toArray()['serialized_blocks'] ?? '');

if ( str_contains($serialized, 'wp:navigation') ) {
    throw new RuntimeException('Structured grid anchors must not lower to navigation labels: ' . $serialized);
}
foreach ( array(
    '<a href="mailto:hello@example.com"><span>Email</span><small>hello@example.com</small></a>',
    '<a href="https://www.behance.net/"><span>Behance</span><small>behance.net</small></a>',
) as $anchor ) {
    if ( ! str_contains($serialized, $anchor) ) {
        throw new RuntimeException('Anchor columns must stay the anchor\'s own children: ' . $serialized);
    }
}

echo "structured-grid-anchor-links-list: passed\n";
