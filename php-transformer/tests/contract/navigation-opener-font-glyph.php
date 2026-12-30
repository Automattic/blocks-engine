<?php
declare(strict_types=1);
require __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A menu toggle drawn by an icon font keeps its glyph, colour and size, read
// at the collapsed viewport, when Core's opener replaces it.
$openerCss = static function (string $icons): string {
    $css = '@font-face{font-family:Icons;font-weight:900;src:url(icons.woff2)}'
        . '.icon{font-family:Icons;font-weight:900;line-height:1}.bars:before{content:"\f0c9"}.times:before{content:"\f00d"}'
        . '.bar{display:flex;height:100px}.toggle{display:none}'
        . '@media (max-width:991px){.toggle{display:block;color:#db6c10;font-size:30px}.panel{display:none}}'
        . '.toggle[aria-expanded=false] .times{display:none}';
    $html = '<!doctype html><html><head><link rel="stylesheet" href="s.css"></head><body><header><nav><div class="bar">'
        . '<a href="/"><img src="logo.svg" alt="Logo" width="100" height="50"></a>'
        . '<button class="toggle navbar-toggler" type="button" aria-expanded="false" aria-label="Toggle navigation">' . $icons . '</button>'
        . '<div class="panel collapse navbar-collapse" id="menu"><ul class="navbar-nav"><li><a href="/a">A</a></li><li><a href="/b">B</a></li><li><a href="/c">C</a></li></ul></div>'
        . '</div></nav></header><main><p>Text</p></main></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html, 's.css' => $css, 'icons.woff2' => 'font')))->toArray();
    return implode("\n", array_column($result['assets'], 'content'));
};
$glyphRule = '/__responsive-container-open::before\{([^}]*)\}/';

$css = $openerCss('<i class="icon bars"></i> <i class="icon times"></i>');
if (1 !== preg_match($glyphRule, $css, $match)) {
    throw new RuntimeException('The opener must paint the toggle\'s icon-font glyph.');
}
foreach (array('content:"\f0c9"', 'font-family:Icons', 'font-size:30px', 'font-weight:900', 'color:#db6c10') as $declaration) {
    if (!str_contains($match[1], $declaration . '!important')) {
        throw new RuntimeException("The opener glyph must state {$declaration}: {$match[1]}");
    }
}
if (!str_contains($css, '__responsive-container-open svg{display:none!important}')) {
    throw new RuntimeException('The source glyph must replace Core\'s icon.');
}

// Two glyphs shown together are not one icon: Core's icon stays.
if (1 === preg_match($glyphRule, $openerCss('<i class="icon bars"></i><i class="icon bars"></i>'))) {
    throw new RuntimeException('Only a single resting glyph may replace Core\'s icon.');
}

echo "navigation-opener-font-glyph: ok\n";
