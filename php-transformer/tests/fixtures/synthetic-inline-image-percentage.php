<?php
declare(strict_types=1);

$css = 'body{margin:0}.column{width:600px}img{max-width:100%}';
return array(
    array(
        'name' => 'clamped percentage width',
        'css' => $css,
        'html' => '<div class="column"><span><img width="1160" style="width:1160%;height:100%" src="square.png"></span></div>',
        'size' => 600,
    ),
    array(
        'name' => 'aligned clamped percentage width',
        'css' => $css . '.column{text-align:center}',
        'html' => '<div class="column"><span><img width="1160" style="width:1160%;height:100%" src="square.png"></span></div>',
        'size' => 600,
    ),
    array(
        'name' => 'percentage max-width',
        'css' => $css . 'img{max-width:50%}',
        'html' => '<div class="column"><span><img width="1160" src="square.png"></span></div>',
        'size' => 300,
    ),
    array(
        'name' => 'intrinsic width attribute',
        'css' => $css . '.column{text-align:right}',
        'html' => '<div class="column"><span><img width="80" src="square.png"></span></div>',
        'size' => 80,
    ),
    array(
        'name' => 'natural image next to text',
        'css' => $css . '.column{text-align:center}',
        'html' => '<div class="column"><span>Before <img src="square.png"> after</span></div>',
        'size' => 120,
    ),
    array(
        'name' => 'flex fill image',
        'css' => $css . '.column{display:flex}img{width:100%;height:100%}',
        'html' => '<div class="column"><img src="square.png"></div>',
        'size' => 600,
    ),
    // The positioned image is the only out-of-flow box, sized by its own
    // (fluid, so not saved on the block) width with an automatic height: it
    // must not fill its containing block's height.
    array(
        'name' => 'positioned image with automatic height',
        'css' => $css . '.hero{position:relative;min-height:600px;display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center}.mascot{position:absolute;left:0;bottom:62px;width:clamp(60px,6.25vw,120px)}',
        'html' => '<div class="column"><div class="hero"><img class="mascot" src="square.png" alt="Mascot"><h1>Title</h1></div></div>',
        'size' => 90,
    ),
    // An authored fill still fills its positioned frame.
    array(
        'name' => 'positioned fill image',
        'css' => $css . '.frame{position:relative;width:300px;height:300px;text-align:center}.cover{position:absolute;inset:0;width:100%;height:100%;object-fit:cover}',
        'html' => '<div class="column"><div class="frame"><img class="cover" src="square.png" alt="Cover"></div></div>',
        'size' => 300,
    ),
);
