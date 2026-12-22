<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// An icon in a list item's line of text is item content, as it is in a
// paragraph. A photo, or an image the author gives its own box, stays a block.
$icon = '<img src="https://example.com/i.png" alt="" width="32" height="33">';
$cases = array(
    'icon before a label'  => array( '', "<li>{$icon} <span>1</span> Adults</li>", true ),
    'icon in a link'       => array( '', "<li><a href=\"/a/\">{$icon} Adults</a></li>", true ),
    'inline-block icon'    => array( 'li img{display:inline-block}', "<li>{$icon} Adults</li>", true ),
    'block image'          => array( 'li img{display:block}', "<li>{$icon} Adults</li>", false ),
    'block image on phone' => array( '@media (max-width:600px){li img{display:block}}', "<li>{$icon} Adults</li>", false ),
    'floated image'        => array( 'li img{float:left}', "<li>{$icon} Adults</li>", false ),
    'flex item'            => array( 'li{display:flex}', "<li>{$icon} Adults</li>", false ),
    'photo and caption'    => array( '', '<li>' . str_replace('"32"', '"320"', $icon) . ' Caption</li>', false ),
    'unknown size'         => array( '', '<li>' . str_replace('width="32"', '', $icon) . ' Caption</li>', false ),
    'fluid width'          => array( 'li img{width:100%}', "<li>{$icon} Caption</li>", false ),
    'image only'           => array( '', "<li>{$icon}</li>", false ),
);
foreach ( $cases as $name => list($css, $item, $isListItem) ) {
    $markup = (new HtmlTransformer())->transform("<style>{$css}</style><ul>{$item}</ul>")->toArray()['serialized_blocks'];
    $actual = 1 === preg_match('#<!-- wp:list-item.*?<img [^>]*>.*?<!-- /wp:list-item -->#s', $markup);
    if ( $actual !== $isListItem || ! str_contains($markup, 'example.com/i.png') ) {
        fwrite(STDERR, "FAIL {$name}: " . $markup . "\n");
        exit(1);
    }
}

echo "List item inline image contract passed.\n";
