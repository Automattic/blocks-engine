<?php
declare(strict_types=1);

/**
 * A definition list whose description holds block content (a nested list).
 *
 * Neither the description-list companion nor the metadata grid accepts block
 * content, so such a list reached the pair lowering, which writes each term
 * and description into one core/list-item's rich text. A block-level
 * description cannot be that rich text: the item was replaced by a group of
 * the description's children, losing its term and placing a `<div>` directly
 * inside the `<ul>`. When the source list is a grid of terms and descriptions,
 * pairs also land in the wrong tracks of that grid. The list must keep every
 * term, and its terms and descriptions as separate grid items.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$passes = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures, &$passes): void {
    if ( $condition ) {
        ++$passes;
        return;
    }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ('' !== $detail ? ' - ' . $detail : '') . PHP_EOL);
};

$list = '<dl class="facts"><dt>Material</dt><dd>Vegan suede</dd><dt>Style choices</dt>'
    . '<dd><ul><li>Rancher hat</li><li>Cowboy hat</li></ul></dd>'
    . '<dt>Crown</dt><dd>Teardrop</dd><dt>Color</dt><dd>Taupe</dd></dl>';

foreach ( array(
    'grid' => '<style>.facts{display:grid;grid-template-columns:auto minmax(0,1fr);column-gap:20px;row-gap:12px}</style>',
    'flow' => '',
) as $variant => $style ) {
    $result = ( new HtmlTransformer() )->transform($style . '<main><section>' . $list . '</section></main>')->toArray();
    $serialized = (string) ( $result['serialized_blocks'] ?? '' );
    $text = preg_replace('/\s+/', ' ', strip_tags($serialized)) ?? '';

    foreach ( array( 'Material', 'Vegan suede', 'Style choices', 'Rancher hat', 'Cowboy hat', 'Crown', 'Teardrop', 'Color', 'Taupe' ) as $phrase ) {
        $assert(str_contains($text, $phrase), $variant . ': "' . $phrase . '" survives conversion', $serialized);
    }
    $assert(1 !== preg_match('#<ul[^>]*>(?:(?!</ul>).)*?<div#s', $serialized), $variant . ': no group is saved directly inside a list', $serialized);
    $assert(1 !== preg_match('#<li><strong>Material</strong>#', $serialized), $variant . ': a term is not merged into its description when a description holds block content', $serialized);
    $assert(1 === preg_match('#<p[^>]*>Style choices</p>#', $serialized), $variant . ': the term of the block-content description is its own block', $serialized);
    $assert(1 === preg_match('#<p[^>]*>Color</p>(?:<!-- /wp:paragraph -->)?(?:<!-- wp:paragraph [^>]*-->)?<p[^>]*>Taupe</p>#', $serialized), $variant . ': later terms and descriptions stay in source order as separate blocks', $serialized);
    if ( 'grid' === $variant ) {
        $assert(1 === preg_match('/<!-- wp:group \{[^}]*"className":"facts[^"]*blocks-engine-css-owned-grid/', $serialized), 'grid: the source grid stays author-owned on the block that carries the terms and descriptions', $serialized);
    }
}

// Inline-only descriptions keep their established lowering.
$inline = ( new HtmlTransformer() )->transform('<main><dl><dt>Office</dt><dd>North Hall</dd></dl></main>')->toArray();
$assert(str_contains((string) ( $inline['serialized_blocks'] ?? '' ), '<dl><dt>Office</dt><dd>North Hall</dd></dl>'), 'an inline-only definition list is unchanged', (string) ( $inline['serialized_blocks'] ?? '' ));

if ( $failures > 0 ) {
    fwrite(STDERR, "Definition list block-content description: {$failures} failure(s), {$passes} pass(es)" . PHP_EOL);
    exit(1);
}

echo "Definition list block-content description: {$passes} assertions passed" . PHP_EOL;
