<?php
declare(strict_types=1);

// A panel without a close control of its own, whose opener the source keeps
// above it and redraws as a cross, is closed by that opener. An opener the
// panel covers still gets the added close button.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;
use Automattic\BlocksEngine\PhpTransformer\WordPress\CapturedDialogBlockContract;

$chrome = HeadlessChrome::find();
if ('' === $chrome) exit(0);
$definition = (new CapturedDialogBlockContract())->definition('unused/captured-dialog');
$page = static function (int $layer, bool $redraws) use ($definition): string {
    $state = $redraws ? ' ' . CaptureEvidence::DIALOG_TRIGGER_STATE . '="' . htmlspecialchars((string) json_encode(array(array('selector' => '', 'tag' => 'div', 'closed' => array('class' => ''), 'opened' => array('class' => 'crossed'), 'classTokensOnly' => true))), ENT_QUOTES) . '"' : '';
    return '<!doctype html><html><head><style>' . $definition['assets']['style.css']
        . 'body{margin:0}.opener{position:absolute;left:200px;top:40px;width:60px;height:60px;z-index:' . $layer . '}.sheet{position:fixed;top:0;left:0;width:100%;height:100%;z-index:50}</style></head><body>'
        . '<header><div id="opener" class="opener" role="button" tabindex="0" aria-label="Menu" aria-controls="sheet"' . $state . '></div>'
        . '<dialog id="sheet" class="sheet" data-blocks-engine-placement="source" data-blocks-engine-triggers="opener"><button type="button" data-blocks-engine-dialog-close="added" aria-label="Close">&times;</button><a href="/one">One</a></dialog></header>'
        . '<main id="page"><a href="/two">Two</a></main><script>' . $definition['view_js'] . '</script><script>addEventListener("load",function(){'
        . 'var opener=document.getElementById("opener"),sheet=document.getElementById("sheet"),added=sheet.querySelector("button"),page=document.getElementById("page");'
        . 'function read(){var top=document.elementFromPoint(230,70);return [sheet.open,sheet.matches(":modal"),top===opener,added.getClientRects().length>0,page.inert,opener.classList.contains("crossed"),opener.getAttribute("aria-expanded"),sheet.contains(document.activeElement)].join()}'
        . 'var seen=[read()];opener.focus();opener.dispatchEvent(new KeyboardEvent("keydown",{key:"Enter",bubbles:true,cancelable:true}));seen.push(read());'
        . 'var steps=sheet.matches(":modal")?[]:[function(){opener.click()},function(){opener.click()},function(){document.dispatchEvent(new KeyboardEvent("keydown",{key:"Escape",bubbles:true,cancelable:true}))}];'
        // A dialog reports its closing in a task of its own.
        . '(function next(){var step=steps.shift();if(step){step();var look=function(){setTimeout(function(){seen.push(read()+","+(document.activeElement===opener));next()},0)};if(sheet.open)look();else sheet.addEventListener("close",look,{once:true});return}var out=document.createElement("output");out.textContent=seen.join("|");document.body.append(out)})()});</script></body></html>';
};
$read = static function (string $html) use ($chrome): array {
    $file = HeadlessChrome::tempDirectory() . '/dialog-opener-' . bin2hex(random_bytes(6)) . '.html';
    file_put_contents($file, $html);
    try {
        $dom = HeadlessChrome::domWhenPresent($chrome, 'file://' . $file, 'output');
    } finally {
        unlink($file);
    }
    return 1 === preg_match('~<output>(.*?)</output>~s', $dom, $match) ? explode('|', $match[1]) : array();
};
$failures = 0;
$check = static function (mixed $expected, mixed $actual, string $message) use (&$failures): void {
    if ($expected !== $actual) { ++$failures; fwrite(STDERR, "FAIL: $message: " . json_encode($actual) . "\n"); }
};

// open, modal layer, opener on top, added button shows, page inert, opener redrawn, expanded, focus inside
$above = $read($page(60, true));
$check('true,false,true,false,true,true,true,true', $above[1] ?? null, 'the opener stays above its panel as the cross, and the page behind is inert');
$check('false,false,true,false,false,false,false,false,true', $above[2] ?? null, 'pressing the opener again closes the panel and restores the page');
$check('true,false,true,false,true,true,true,true,false', $above[3] ?? null, 'the opener opens it again');
$check('false,false,true,false,false,false,false,false,true', $above[4] ?? null, 'Escape closes the panel and returns to its opener');
$check('true,true,false,true,false,true,true,true', $read($page(10, true))[1] ?? null, 'an opener under its panel leaves the added close button');
$check('true,true,false,true,false,false,true,true', $read($page(60, false))[1] ?? null, 'an opener that keeps its look is no close control');
if ($failures) exit(1);
echo "Captured dialog opener above panel passed\n";
