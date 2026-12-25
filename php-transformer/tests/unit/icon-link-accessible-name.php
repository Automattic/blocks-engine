<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// #6015: a link whose only content is a named icon holds no text, but it is a
// working control. It must keep its destination, icon element and name.
$transform = static fn (string $html): string => (string) (new HtmlTransformer())->transform($html)->toArray()['serialized_blocks'];
$icon = '<span class="icon icon-next" role="img" aria-label="Next" title="Next"></span>';
$list = static fn (string $item): string => '<ul><li><a href="/page/1/">1</a></li><li>' . $item . '</li></ul>';
$paint = '<style>.icon-next::before{content:"\\203A"}</style>';

$kept = array(
    'list item'                  => array( $list('<a href="/page/2/">' . $icon . '</a>'), 'li' ),
    'only list item'             => array( '<ul><li><a href="/page/2/">' . $icon . '</a></li></ul>', 'li' ),
    'nested inline wrapper'      => array( $list('<a href="/page/2/"><b>' . $icon . '</b></a>'), 'li' ),
    'icon painted by a pseudo'   => array( $paint . $list('<a href="/page/2/">' . $icon . '</a>'), 'li' ),
    'name on the link'           => array( $list('<a href="/page/2/" aria-label="Next"><span class="icon icon-next"></span></a>'), 'li' ),
    'paragraph'                  => array( '<p><a href="/page/2/">' . $icon . '</a></p>', 'p' ),
    'paragraph with other text'  => array( '<p>More <a href="/page/2/">' . $icon . '</a></p>', 'p' ),
    'on its own'                 => array( '<a href="/page/2/">' . $icon . '</a>', 'p' ),
);
foreach ( $kept as $case => list($html, $host) ) {
    $markup = $transform($html);
    $document = new DOMDocument();
    $document->loadHTML('<?xml encoding="UTF-8"><body>' . $markup . '</body>', LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($document);
    $links = $xpath->query('//' . $host . '//a[@href="/page/2/"]');
    if ( 1 !== $links->length
        || 1 !== $xpath->query('.//*[contains(concat(" ", @class, " "), " icon-next ")]', $links->item(0))->length
        || 1 !== $xpath->query('descendant-or-self::*[@aria-label="Next"]', $links->item(0))->length ) {
        throw new RuntimeException($case . ': the named icon link must keep its destination, icon and name: ' . $markup);
    }
}

// Without a destination, an icon or an exposed name there is no such control.
$numbered = '<!-- wp:list --><ul class="wp-block-list"><!-- wp:list-item --><li><a href="/page/1/">1</a></li><!-- /wp:list-item --></ul><!-- /wp:list -->';
$emptyParagraph = '<!-- wp:paragraph {"className":"blocks-engine-empty-source-paragraph"} --><p class="blocks-engine-empty-source-paragraph"></p><!-- /wp:paragraph -->';
$unchanged = array(
    'empty link in a list item'      => array( $list('<a href="/page/2/"></a>'), $numbered ),
    'unnamed icon in a list item'    => array( $list('<a href="/page/2/"><span class="icon"></span></a>'), $numbered ),
    'blank name'                     => array( $list('<a href="/page/2/"><span class="icon" aria-label=" "></span></a>'), $numbered ),
    'name hidden from assistive use' => array( $list('<a href="/page/2/"><span aria-hidden="true">' . $icon . '</span></a>'), $numbered ),
    'no destination'                 => array( $list('<a>' . $icon . '</a>'), $numbered ),
    'unsafe destination'             => array( $list('<a href="javascript:void(0)">' . $icon . '</a>'), $numbered ),
    'named icon outside a link'      => array( $list($icon), $numbered ),
    'empty link in a paragraph'      => array( '<p><a href="/page/2/"></a></p>', $emptyParagraph ),
    'unnamed icon in a paragraph'    => array( '<p><a href="/page/2/"><span class="icon"></span></a></p>', $emptyParagraph ),
    'empty link on its own'          => array(
        '<a href="/page/2/"></a>',
        '<!-- wp:paragraph {"className":"blocks-engine-synthetic-paragraph"} --><p class="blocks-engine-synthetic-paragraph"><a href="/page/2/"></a></p><!-- /wp:paragraph -->',
    ),
);
foreach ( $unchanged as $case => list($html, $expected) ) {
    $markup = $transform($html);
    if ( $expected !== $markup ) {
        throw new RuntimeException($case . ': output must not change: ' . $markup);
    }
}

echo "Named icon link passed\n";
