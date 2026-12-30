<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// On phones the header hides the box around its links and shows a separate
// menu button. Core's button renders inside the navigation, so every box from
// the hidden one down to the navigation must be unboxed there, or the phone
// header has no menu button. A stylesheet link beside the menu draws nothing
// and does not change that. A hidden box that also holds something else is
// not unboxed as a whole.
$header = static fn (string $beside): string => '<style>.row{display:flex}.toggle{display:none;width:22px;height:22px}.toggle div{height:2px;background:#000}'
    . '@media (max-width:640px){#links{display:none}.toggle{display:block}}</style>'
    . '<header><div class="row"><strong>Site</strong><div class="toggle" role="button" aria-label="Menu" aria-expanded="false"><div></div><div></div></div>'
    . '<div id="links">' . $beside . '<div class="inner"><nav><div><a href="/">Home</a></div><div><a href="/news/">News</a></div></nav></div><link rel="stylesheet" href="/nav.css"></div></div></header>';
$css = static function (string $html): string {
    $result = (new HtmlTransformer())->transform($html, array())->toArray();
    if (!str_contains((string) $result['serialized_blocks'], '"overlayMenu":"mobile"')) {
        throw new RuntimeException('The links become a navigation with a phone menu button: ' . $result['serialized_blocks']);
    }

    return implode("\n", array_column($result['assets'], 'content'));
};
$unboxed = '/@media\(max-width:640px\)\{.*\.wp-block-group:has\(> \.wp-block-navigation[^{]*,\.wp-block-group:has\(> :only-child>\.wp-block-navigation[^,{]*:only-child\)\{display:contents!important\}/s';
if (1 !== preg_match($unboxed, $css($header('')))) {
    throw new RuntimeException('The hidden box and the wrapper inside it are unboxed where the menu button shows.');
}
if (1 === preg_match($unboxed, $css($header('<p>Call us</p>')))) {
    throw new RuntimeException('A hidden box that holds more than the menu is not unboxed.');
}

fwrite(STDOUT, "The phone menu button is not hidden by a box around the links.\n");
