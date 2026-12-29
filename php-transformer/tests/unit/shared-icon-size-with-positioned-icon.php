<?php
declare(strict_types=1);

// One rule sizes every icon on the page: a flex item, a positioned icon and an
// icon in normal flow that a later rule makes larger. The flow icon's figure
// must not keep the small size, or its row is laid out around a 24px box.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$icon = static fn (string $class): string => '<svg class="' . $class . '" viewBox="0 0 24 24"><path d="M0 0h24v24H0z"/></svg>';
$css = static function (string $extra) use ($icon): string {
    $result = (new HtmlTransformer())->transform(
        '<!doctype html><html><head><style>.icon{width:24px;height:24px}.profile .avatar{width:90px;height:90px}.pin{position:absolute;top:0;left:0}.row{display:flex}</style></head><body>'
        . '<div class="profile row"><a href="https://example.org/team"><div class="wrap">' . $icon('icon avatar') . '</div></a><div><p>Kitchen team</p></div></div>'
        . '<div class="row">' . $icon('icon') . '<p>Search</p></div>' . $extra . '</body></html>',
        array()
    )->toArray();
    return implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $result['assets'] ?? array()));
};
$guarded = '/(?:^|[}\s])\.icon:not\(:where\(\.blocks-engine-synthetic-image-figure[^{]*\{width:24px;height:24px\}/';
$unguarded = '/(?:^|[}\s])\.icon\{[^}]*(?:width|height):24px/';
foreach ( array( 'without' => '', 'with' => '<div style="position:relative">' . $icon('icon pin') . '<p>Menu</p></div>' ) as $case => $extra ) {
    $sheet = $css($extra);
    if ( 1 !== preg_match($guarded, $sheet) || 1 === preg_match($unguarded, $sheet) ) {
        fwrite(STDERR, "A page {$case} a positioned icon keeps the shared icon size on the larger icon's figure.\n");
        exit(1);
    }
}
echo "shared-icon-size-with-positioned-icon: ok\n";
