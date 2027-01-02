<?php

declare(strict_types=1);

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence as Capture;

$css = <<<'CSS'
body{margin:0}
button{font:inherit;display:flex;align-items:center;background:none;border:0;padding:0;color:inherit}
.exhibit{position:relative;background:#244;color:#fff}
.frame{height:40vw;min-height:240px;display:flex;align-items:center}
.frame[hidden]{display:none}
.frame h2{margin:0 8vw}
.pager,.steps{display:flex;position:absolute;bottom:4vw;gap:12px}
.pager{left:8vw}.steps{right:8vw}
.pager button{height:32px}
.pager button::after{content:"";width:8px;height:8px;background:#ace}
.pager button[aria-pressed=true]::after{width:22px;background:#fff}
.steps button{width:34px;height:34px;justify-content:center;border:1px solid #ace;background:#345}
.steps svg{width:18px;height:18px}
@media(max-width:600px){.frame{height:85vw;align-items:flex-end}.frame h2{margin-bottom:64px}.steps button{width:26px;height:26px}}
CSS;
$fixture = static function (bool $captured) use ($css): array {
    $root = $captured ? ' ' . Capture::GALLERY : '';
    $stage = $captured ? ' ' . Capture::GALLERY_STAGE . ' ' . Capture::GALLERY_INITIAL . '="0"' : '';
    $html = '<!doctype html><html><head><title>Exhibit</title><link rel="stylesheet" href="style.css">';
    if ($captured) {
        $html .= '<style>[' . Capture::GALLERY_FRAME . ']:not([hidden]){display:block!important}</style>';
    }
    $html .= '</head><body><main><section class="exhibit" aria-roledescription="carousel"' . $root . '><div aria-live="polite"' . $stage . '>';
    foreach (array('First view', 'Second view') as $index => $heading) {
        $frame = $captured ? ' ' . Capture::GALLERY_FRAME . '="' . $index . '" ' . Capture::GALLERY_DISPLAY . '="flex"' : '';
        $html .= '<div class="frame"' . $frame . ($index ? ' hidden' : '') . '><h2>' . $heading . '</h2></div>';
    }
    $html .= '</div><div class="pager" role="group"><button data-slide="0" aria-pressed="true" aria-label="Show slide 1"></button><button data-slide="1" aria-pressed="false" aria-label="Show slide 2"></button></div><div class="steps">';
    foreach (array(-1 => 'Previous', 1 => 'Next') as $direction => $label) {
        $html .= '<button aria-label="' . $label . ' slide"' . ($captured ? ' ' . Capture::GALLERY_DIRECTION . '="' . $direction . '"' : '') . '><svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor"><path d="M4 10h12"/></svg></button>';
    }
    return array('entrypoint' => 'index.html', 'files' => array('index.html' => $html . '</div></section></main></body></html>', 'style.css' => $css));
};

return array('files' => $fixture(false), 'capture' => $fixture(true));
