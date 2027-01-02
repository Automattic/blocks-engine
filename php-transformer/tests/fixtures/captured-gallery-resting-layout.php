<?php
declare(strict_types=1);

require_once __DIR__ . '/captured-components.php';

$css = <<<'CSS'
*{box-sizing:border-box}body{margin:0;font:16px Arial}[hidden]{display:none!important}
button,a{color:inherit;font:inherit;background:none;border:none;padding:0;text-decoration:none}
.exhibit{position:relative;background:#def}.panel{display:flex;align-items:center;height:clamp(220px,32vw,480px)}
.caption{margin-left:8vw;padding-bottom:20px}.caption h1,.caption h2{margin:0;font-size:clamp(24px,4vw,60px)}
.caption .cta{display:inline-flex;padding:8px 16px;background:#315;color:#fff;text-decoration:none}
.pager,.steps{position:absolute;bottom:14px;display:flex;gap:8px}.pager{left:8vw}.steps{right:5vw}
button{display:flex;align-items:center;justify-content:center}
.pager button{height:32px}.pager button::after{content:"";width:6px;height:6px;border-radius:8px;background:#467;transition:.2s}
.pager button[aria-pressed=true]::after{width:19px}.steps button{width:34px;height:34px;background:#abc}
@media(max-width:530px){.panel{height:330px;align-items:flex-end}.caption{padding-bottom:60px}.steps button{width:27px;height:27px}}
CSS;

$make = static function (bool $captured) use ($css): string {
    $root = $captured ? ' data-blocks-engine-capture-gallery data-blocks-engine-capture-gallery-source="#exhibit" data-blocks-engine-capture-gallery-capture-width="1440"' : '';
    $stage = $captured ? ' data-blocks-engine-capture-gallery-stage data-blocks-engine-capture-gallery-initial="0"' : '';
    $frames = '';
    foreach (array('Morning light', 'Evening light') as $index => $title) {
        $state = $index ? ' hidden' : '';
        if ($captured) $state .= ' data-blocks-engine-capture-gallery-frame="' . $index . '" data-blocks-engine-capture-gallery-display="flex" style="transform:none;display:' . ($index ? 'none' : 'flex') . ' !important"';
        $heading = $index ? 'h2' : 'h1';
        $frames .= '<div class="panel"' . $state . '><div class="caption"><' . $heading . '>' . $title . '</' . $heading . '><a class="cta" href="/catalogue">See the collection</a></div></div>';
    }
    $steps = '';
    foreach (array(-1 => 'Previous slide', 1 => 'Next slide') as $direction => $label) {
        $binding = $captured ? ' data-blocks-engine-capture-gallery-direction="' . $direction . '"' : '';
        $steps .= '<button aria-label="' . $label . '"' . $binding . '>' . '<svg aria-hidden="true" width="16" height="16" viewBox="0 0 20 20" fill="none" stroke="currentColor"><path d="M3 10h14"/></svg>' . '</button>';
    }
    $menu = $captured ? '<nav><div><button id="more" aria-haspopup="menu" aria-expanded="false" aria-controls="options" data-blocks-engine-capture-dialog-trigger="options">Explore <svg aria-hidden="true" viewBox="0 0 20 20" width="16" height="16" fill="none" stroke="currentColor"><path d="m4 6 6 7 6-7"/></svg></button><div id="options" data-blocks-engine-capture-dialog-panel="options" hidden><a href="/archive">Archive</a><a href="/about">About</a></div></div><a href="/contact">Contact</a></nav>' : '';
    return '<!doctype html><html><head><style>' . $css . '</style></head><body>' . $menu . '<main><section class="exhibit" id="exhibit" aria-roledescription="carousel"' . $root . '><div aria-live="polite"' . $stage . '>' . $frames . '</div><div class="pager"><button data-slide-index="0" aria-label="Show first" aria-pressed="true"></button><button data-slide-index="1" aria-label="Show second" aria-pressed="false"></button></div><div class="steps">' . $steps . '</div></section></main></body></html>';
};

$entry = 'website/index.html';
$cycle = array('selector' => '#exhibit', 'viewport' => array('width' => 1440), 'coverage' => 'complete', 'restoration' => 'verified', 'frames' => array(array('key' => 'first'), array('key' => 'second')));
$components = captured_components(array(array('kind' => 'gallery', 'status' => 'no-dialog', 'gallery' => array('inline' => $cycle))));
return array(
    'files' => array('entrypoint' => 'index.html', 'files' => array('index.html' => $make(false))),
    'capture' => array('entrypoint' => $entry, 'files' => array(
        $entry => $make(true),
        'capture-receipt.json' => json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => array(array('url' => 'https://neutral.test/', 'path' => $entry))), JSON_THROW_ON_ERROR),
        'interaction-states.json' => json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v2', 'pages' => array(array('sourceUrl' => 'https://neutral.test/', 'components' => $components))), JSON_THROW_ON_ERROR),
    )),
);
