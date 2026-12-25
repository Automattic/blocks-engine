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
    'title on the link'          => array( $paint . $list('<a href="/page/2/" title="Next"><i class="icon icon-next"></i></a>'), 'li', '' ),
    'title, in a paragraph'      => array( $paint . '<p><a href="/page/2/" title="Next"><i class="icon icon-next"></i></a></p>', 'p', '' ),
    'title, icon before text'    => array( $paint . $list('<a href="/page/2/" title="Next"><i class="icon icon-next"></i> Next</a>'), 'li', '' ),
    'painted, no name'           => array( $paint . $list('<a href="/page/2/"><i class="icon icon-next"></i></a>'), 'li', '' ),
    'background image, no name'  => array( '<style>.icon-next{display:inline-block;width:18px;height:18px;background-image:url(next.png)}</style>' . $list('<a href="/page/2/"><i class="icon icon-next"></i></a>'), 'li', '' ),
    'breadcrumb trail'           => array( $paint . '<ol class="breadcrumb"><li><a href="/page/2/" title="Next"><i class="icon icon-next"></i></a></li><li><span class="current">Blog</span></li></ol>', 'li', '' ),
    'on its own'                 => array( '<a href="/page/2/">' . $icon . '</a>', 'p' ),
);
foreach ( $kept as $case => $row ) {
    list($html, $host) = $row;
    // A painted icon needs no ARIA name; its link keeps the title it has.
    $named = isset($row[2]) ? 'self::a[' . (str_contains($html, 'title="Next"') ? '@title="Next"' : 'not(@title)') . ']' : 'descendant-or-self::*[@aria-label="Next"]';
    $markup = $transform($html);
    $document = new DOMDocument();
    $document->loadHTML('<?xml encoding="UTF-8"><body>' . $markup . '</body>', LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($document);
    $links = $xpath->query('//' . $host . '//a[@href="/page/2/"]');
    if ( 1 !== $links->length
        || 1 !== $xpath->query('.//*[contains(concat(" ", @class, " "), " icon-next ")]', $links->item(0))->length
        || 1 !== $xpath->query($named, $links->item(0))->length
        || ( str_contains($html, 'breadcrumb') && ! str_contains($markup, '>Blog<') ) ) {
        throw new RuntimeException($case . ': the named icon link must keep its destination, icon and name: ' . $markup);
    }
}

// Without a destination, an icon or an exposed name there is no such control.
$numbered = '<!-- wp:list --><ul class="wp-block-list"><!-- wp:list-item --><li><a href="/page/1/">1</a></li><!-- /wp:list-item --></ul><!-- /wp:list -->';
$emptyParagraph = '<!-- wp:paragraph {"className":"blocks-engine-empty-source-paragraph"} --><p class="blocks-engine-empty-source-paragraph"></p><!-- /wp:paragraph -->';
$unchanged = array(
    'empty link in a list item'      => array( $list('<a href="/page/2/"></a>'), $numbered ),
    'empty list item'                => array( $list(''), $numbered ),
    'titled link, nothing painted'   => array( $list('<a href="/page/2/" title="Next"></a>'), $numbered ),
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

// A dropped item is reported when its own box shows, and only then.
$codes = static fn (string $html): array => array_column((new HtmlTransformer())->transform($html)->toArray()['diagnostics'], 'code');
if ( ! in_array('html_empty_list_item_dropped', $codes('<style>.rule{height:4px;background:#c00}</style><ul><li>One</li><li class="rule"></li></ul>'), true)
    || in_array('html_empty_list_item_dropped', $codes($list('')), true) ) {
    throw new RuntimeException('A list item dropped with a visible box of its own must be reported, an empty one not.');
}

echo "Named icon link passed\n";
