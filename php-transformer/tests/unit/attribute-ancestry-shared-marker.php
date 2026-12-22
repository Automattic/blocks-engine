<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticCssCascade;

$failures = 0;
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if ( ! $condition ) {
        ++$failures;
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
    }
};

$box = '<div class="item" id="%s"><p>Text %s</p></div>';
$button = '<a class="item" id="%s" href="/go" style="display:inline-block;padding:9px 20px;background:#222;color:#fff">Go %s</a>';
$image = '<img class="item" id="%s" src="photo.png" alt="Photo %s">';
$link = '<div><a class="item" id="%s-link" href="/read">Read %s</a></div>';

// One rule scoped by an ancestor's data attribute, which lowering drops. Each
// row repeats `each` per match and adds `once` a single time; `target` finds
// the element that shows a match's style from the element with its text or image.
$rows = array(
    'box'                      => array( 'selector' => '.frame[data-x="y"] .item', 'each' => $box ),
    'direct child'             => array( 'selector' => '.frame[data-x="y"] > .item', 'each' => $box ),
    'button'                   => array( 'selector' => '.frame[data-x="y"] .item', 'each' => $button ),
    'image'                    => array( 'selector' => '.frame[data-x="y"] .item', 'each' => $image ),
    'box, button and image'    => array( 'selector' => '.frame[data-x="y"] .item', 'each' => $box . $button . $image ),
    'box beside a single link' => array( 'selector' => '.frame[data-x="y"] .item', 'each' => $box, 'once' => $link ),
);
$device = '[data-blocks-engine-capture-device-document="%s"]';
$gates = array(
    'ungated'               => array(),
    'gated'                 => array( 'desktop' ),
    'gated for two devices' => array( 'desktop', 'tablet' ),
);
$expand = static function (string $template, string $prefix): string {
    $copy = 0;
    return (string) preg_replace_callback('/%s/', static function () use (&$copy, $prefix): string {
        return $prefix . '-' . intdiv($copy++, 2);
    }, $template);
};

foreach ( $rows as $name => $row ) {
    foreach ( $gates as $gating => $devices ) {
        if ( 2 === count($devices) && $box !== $row['each'] ) continue;
        $prefix = array() === $devices ? '' : ':where(' . implode(',', array_map(static fn (string $name): string => sprintf($device, $name), $devices)) . ') ';
        $sizes = array();
        foreach ( array( 4, 40 ) as $count ) {
            $label = "$name, $gating, $count matches";
            $items = $expand($row['once'] ?? '', 'once');
            for ( $index = 0; $index < $count; ++$index ) $items .= $expand($row['each'], 'match' . $index);
            $others = $expand($row['each'], 'other');
            $body = '<main><div class="frame" data-x="y">' . $items . '</div><div class="frame" data-x="n">' . $others . '</div></main>';
            if ( '' !== $prefix ) {
                // The other documents repeat the ids and name themselves in the text.
                $page = $body;
                $body = '';
                foreach ( array( ...$devices, 'mobile' ) as $variant ) {
                    $labels = array( 'Text ', 'Go ', 'Photo ', 'Read ', 'once-' );
                    $variantPage = 'desktop' === $variant ? $page : str_replace($labels, array( "Text $variant-", "Go $variant-", "Photo $variant-", "Read $variant-", "$variant-once-" ), $page);
                    $body .= '<div data-blocks-engine-capture-device-document="' . $variant . '" data-blocks-engine-capture-document-scope="">' . $variantPage . '</div>';
                }
            }
            $result = ( new HtmlTransformer() )->transform('<style>' . $prefix . $row['selector'] . '{clear:both}</style>' . $body)->toArray();
            $sheets = array_filter($result['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? ''));
            $published = implode("\n", array_column(array_filter($sheets, static fn (array $asset): bool => 'editor-static-state' !== ($asset['source'] ?? '')), 'content'));
            $sizes[$count] = preg_match_all('/[^{}]*(?=\{[^{}]*clear:both)/', $published, $selectors) ? strlen(implode('', $selectors[0])) : 0;

            foreach ( array( 'published page' => false, 'editor canvas' => true ) as $surface => $renamesIds ) {
                // The cascade's matcher reads an editor anchor class as the id
                // itself; browsers do not. Under another name it is a class.
                $plain = static fn (string $text): string => str_replace('blocks-engine-editor-anchor-', 'anchor-of-', $text);
                $dom = new DOMDocument();
                @$dom->loadHTML('<html><body>' . $plain((string) ($result['serialized_blocks'] ?? '')) . '</body></html>');
                $xpath = new DOMXPath($dom);
                if ( $renamesIds ) {
                    // The canvas gives each block its client id.
                    foreach ( iterator_to_array($xpath->query('//*[@id][contains(@class,"anchor-of-")]')) as $index => $element ) $element->setAttribute('id', 'block-' . $index);
                }
                $cascade = new StaticCssCascade($dom, $plain($renamesIds ? implode("\n", array_column($sheets, 'content')) : $published));
                $styled = array();
                foreach ( $xpath->query('//body//*') as $element ) {
                    if ( 'both' === ($cascade->resolve($element, array( 'clear' ), array())['clear'] ?? '') ) {
                        $styled[] = trim('img' === $element->tagName ? $element->getAttribute('alt') : $element->textContent);
                    }
                }
                preg_match_all('/(?:Text|Go|Read|Photo) [a-z]+\d*-\d+/', $items, $labels);
                $expected = $labels[0];
                if ( in_array('tablet', $devices, true) ) {
                    foreach ( $labels[0] as $text ) $expected[] = str_replace(array( ' once-', ' ' ), array( ' tablet-once-', ' tablet-' ), $text);
                }
                // In the canvas a link's paragraph shares its anchor class.
                if ( $renamesIds ) $styled = array_values(array_unique($styled));
                sort($expected);
                sort($styled);
                $assert($expected === $styled, "$label: the $surface styles exactly the matching elements. Extra: " . json_encode(array_values(array_diff($styled, $expected))) . ' missing: ' . json_encode(array_values(array_diff($expected, $styled))) . ' counts ' . count($styled) . '/' . count($expected));
            }
        }
        $assert(0 < $sizes[4] && $sizes[4] === $sizes[40], "$name, $gating: the selector is as long for 40 matches as for 4. Got: " . json_encode($sizes));
    }
}

exit($failures ? 1 : 0);
