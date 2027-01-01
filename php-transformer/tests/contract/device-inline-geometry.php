<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssCascade;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};

$html = <<<'HTML'
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Device inline geometry</title>
<script data-blocks-engine-capture-device-selection="">(function(){var rules=[{userAgent:"iPad",flags:"i",document:"tablet"}],key="desktop";for(var i=0;i<rules.length;i++){if(new RegExp(rules[i].userAgent,rules[i].flags).test(navigator.userAgent)){key=rules[i].document;break;}}document.documentElement.setAttribute('data-blocks-engine-capture-selected-document',key);})();</script>
<style>body{margin:0;font-family:sans-serif}.after{background:#5d1ff2;color:#fff;padding:16px}</style></head><body>
<script data-blocks-engine-capture-device-body="">(function(){var key=document.documentElement.getAttribute('data-blocks-engine-capture-selected-document');document.addEventListener('DOMContentLoaded',function(){document.querySelectorAll('[data-blocks-engine-capture-device-inline]').forEach(function(node){var styles=JSON.parse(node.getAttribute('data-blocks-engine-capture-device-inline'));if(Object.prototype.hasOwnProperty.call(styles,key))node.setAttribute('style',styles[key]);});});})();</script>
<div data-blocks-engine-capture-device-document="desktop"><main>
<div role="note" style="box-sizing:border-box;max-width:1120px;display:flex;align-items:center;justify-content:center;padding:12px;border:1px dashed #999;width:100%;min-height:1120px" data-blocks-engine-capture-device-inline="{&quot;tablet&quot;:&quot;box-sizing:border-box;max-width:820px;display:flex;align-items:center;justify-content:center;padding:12px;border:1px dashed #999;width:100%;min-height:820px&quot;}">Embedded feed placeholder</div>
<div class="after">After the placeholder</div>
</main></div></body></html>
HTML;
$result = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => $html),
))->toArray();
$markup = (string) $result['serialized_blocks'];
$assert(str_contains($markup, 'data-blocks-engine-capture-device-inline'), 'The public compilation retains the runtime inline binding.');
$document = new DOMDocument();
@$document->loadHTML($markup);
$xpath = new DOMXPath($document);
$target = $xpath->query('//*[text()="Embedded feed placeholder"]')->item(0);
$assert($target instanceof DOMElement, 'The placeholder survives lowering.');
$css = implode("\n", array_column($result['assets'] ?? array(), 'content'));
preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);

foreach (array('desktop' => 1120, 'tablet' => 820) as $device => $expected) {
    $winners = array();
    foreach ($rules as $order => $rule) {
        $selector = CssSelectorMatcher::parse(trim($rule[1]));
        if (! CssSelectorMatcher::matches($target, $selector)['matches']) continue;
        foreach (SourceDeclarations::parse($rule[2]) as $property => $value) {
            $candidate = array('value' => $value, 'important' => str_contains($value, '!important'), 'inline' => false,
                'specificity' => array_values(CssSelectorMatcher::specificityCounts($selector)), 'order' => $order);
            if (! isset($winners[$property]) || CssCascade::wins($candidate, $winners[$property])) $winners[$property] = $candidate;
        }
    }
    // The preserved device runtime replaces the style attribute at DOMContentLoaded.
    if ('tablet' === $device) {
        preg_match('/<!-- wp:paragraph (.*?) -->/', $markup, $block);
        $attributes = json_decode($block[1], true, 512, JSON_THROW_ON_ERROR);
        $variants = json_decode($attributes['metadata']['blocksEngineRuntimeAttributes']['data-blocks-engine-capture-device-inline'], true, 512, JSON_THROW_ON_ERROR);
        foreach (SourceDeclarations::parse($variants[$device]) as $property => $value) {
            $candidate = array('value' => $value, 'important' => str_contains($value, '!important'), 'inline' => true,
                'specificity' => array(0, 0, 0), 'order' => count($rules));
            if (! isset($winners[$property]) || CssCascade::wins($candidate, $winners[$property])) $winners[$property] = $candidate;
        }
    }
    foreach (array('min-height', 'max-width') as $property) {
        $assert(($expected . 'px') === CssValueInspector::comparable($winners[$property]['value'] ?? ''), "{$device}: {$property} computes {$expected}px, allowing the following block at y={$expected}.");
    }
}

// A fixed media frame is pinned only when every device's stylesheets agree on
// its height: the pin is important and would replace a device's own height.
foreach (array('differing' => array('79px', false), 'agreeing' => array('176px', true)) as $case => list($mobileHeight, $pinned)) {
    $sheet = static fn (string $devices, string $css): string => '<style media="not all" data-blocks-engine-capture-device-style="' . $devices . '" data-blocks-engine-capture-source-media="all">' . $css . '</style>';
    $result = (new ArtifactCompiler())->compile(array(
        'entrypoint' => 'index.html',
        'files' => array('index.html' => '<!doctype html><html lang="en"><head><title>Device media height</title>'
            . $sheet('mobile', '#media{width:88px;height:' . $mobileHeight . '}') . $sheet('desktop tablet', '#media{width:212px;height:176px}')
            . '<script data-blocks-engine-capture-device-selection="">document.documentElement.setAttribute("data-blocks-engine-capture-selected-document","desktop")</script></head>'
            . '<body><main><h1>Title</h1><div id="media"><div><img src="picture.png" alt="Picture" width="212" height="176" style="object-fit:cover"></div></div><p>After</p></main></body></html>'),
    ))->toArray();
    $css = implode("\n", array_column($result['assets'] ?? array(), 'content'));
    $assert($pinned === (1 === preg_match('/\.be-inline-geometry-[a-f0-9]+\{height:176px !important\}/', $css)), "{$case} device stylesheet heights: the desktop height is " . ($pinned ? 'pinned.' : 'not pinned over the mobile one.'));
    $assert(str_contains($css, 'height:' . $mobileHeight), "{$case}: the mobile stylesheet keeps its height.");
}

// The device runtime removes a declaration by replacing the style attribute; a
// carrier rule has to stop matching there, or it freezes the default's value.
$result = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => '<!doctype html><html lang="en"><head><title>Dropped device inline</title>'
        . '<script data-blocks-engine-capture-device-selection="">document.documentElement.setAttribute("data-blocks-engine-capture-selected-document","desktop")</script></head>'
        . '<body><main><h1>Title</h1><div id="line" style="min-height:40px;animation-name:none !important" data-blocks-engine-capture-device-inline="{&quot;mobile&quot;:&quot;&quot;,&quot;tablet&quot;:&quot;min-height:20px&quot;}"><p>Line</p></div></main></body></html>'),
))->toArray();
$css = implode("\n", array_column($result['assets'] ?? array(), 'content'));
$not = static fn (string $device): string => ':not([data-blocks-engine-capture-selected-document="' . $device . '"])';
$assert(1 === preg_match('/([^{}]*)\{animation-name:none !important\}/', $css, $rule), 'The default inline animation override is carried by its own rule.');
$assert(str_starts_with(trim($rule[1]), ':where(:root' . $not('mobile') . $not('tablet') . ') .be-inline-geometry-'), 'A declaration both devices drop applies on neither: ' . $rule[1]);
$assert(1 === preg_match('/([^{}]*)\{min-height:40px\}/', $css, $rule) && str_starts_with(trim($rule[1]), ':root:where(' . $not('mobile') . ') '), 'A declaration one device restates is scoped away only from the device that drops it.');

// Margins and picture sizes stay native only when every device's stylesheets
// agree on them: a native value is saved inline and would replace a device's own.
foreach (array('differing' => array('0 0 36px', '280px', false), 'agreeing' => array('82px 0 10px', '134px', true)) as $case => list($mobileMargin, $mobileWidth, $native)) {
    $sheet = static fn (string $devices, string $margin, string $width): string => '<style media="not all" data-blocks-engine-capture-device-style="' . $devices . '" data-blocks-engine-capture-source-media="all">'
        . '#card{margin:' . $margin . '}#picture{width:' . $width . ';height:134px;object-fit:cover}</style>';
    $result = (new ArtifactCompiler())->compile(array(
        'entrypoint' => 'index.html',
        'files' => array('index.html' => '<!doctype html><html lang="en"><head><title>Device box geometry</title>'
            . $sheet('mobile', $mobileMargin, $mobileWidth) . $sheet('desktop tablet', '82px 0 10px', '134px')
            . '<script data-blocks-engine-capture-device-selection="">document.documentElement.setAttribute("data-blocks-engine-capture-selected-document","desktop")</script></head>'
            . '<body><main><h1>Title</h1><div id="card"><p>One</p><p>Two</p></div><div><img id="picture" src="picture.png" alt="Picture" width="280" height="256"></div><p>After</p></main></body></html>'),
    ))->toArray();
    $markup = (string) $result['serialized_blocks'];
    $css = implode("\n", array_column($result['assets'] ?? array(), 'content'));
    $assert($native === str_contains($markup, 'margin-top:82px'), "{$case} device margins: the desktop margin is " . ($native ? 'saved inline.' : 'not saved inline over the mobile one.'));
    $assert($native === str_contains($markup, 'width:134px'), "{$case} device picture widths: the desktop width is " . ($native ? 'saved inline.' : 'not saved inline over the mobile one.'));
    $assert(str_contains($css, 'margin:' . $mobileMargin) && str_contains($css, 'width:' . $mobileWidth), "{$case}: the mobile stylesheet keeps its margin and width.");
}

// A device-owned inline margin stays above the author margin rules it beat in
// the source, although those are published above their own source weight.
$result = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => '<!doctype html><html lang="en"><head><title>Device list indent</title><style>.rich ul{margin-inline:.5em 0}</style></head>'
        . '<body><main class="rich"><h1>Title</h1><ul style="margin-left:40px" data-blocks-engine-capture-device-inline="{&quot;mobile&quot;:&quot;margin-left:40px;font-size:12px&quot;}"><li><p>One</p></li><li><p>Two</p></li></ul></main></body></html>'),
))->toArray();
$css = implode("\n", array_column($result['assets'] ?? array(), 'content'));
$weight = static function (string $body) use ($css, $assert): array {
    $assert(1 === preg_match('/([^{}]+)\{' . preg_quote($body, '/') . '\}/', $css, $rule), "The stylesheet declares {$body}.");
    return array_values(CssSelectorMatcher::specificityCounts(CssSelectorMatcher::parse(trim($rule[1]))));
};
$assert(($weight('margin-left:40px') <=> $weight('margin-inline:.5em 0')) > 0, 'The inline list indent outranks the stylesheet margin.');

// Desktop states a centred column and a side padding of its own; phones state neither.
$result = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => '<!doctype html><html lang="en"><head><title>Device shorthand</title><style>.box{padding:24px 18px}</style></head><body><main><h1>Title</h1>'
        . '<div class="column" style="max-width:940px;margin:20px auto" data-blocks-engine-capture-device-inline="{&quot;mobile&quot;:&quot;--gap:1px&quot;}"><p>One</p></div>'
        . '<div class="box" style="padding-left:36px;padding-right:36px" data-blocks-engine-capture-device-inline="{&quot;mobile&quot;:&quot;&quot;}"><p>Two</p><p>Three</p></div></main></body></html>'),
))->toArray();
$css = implode("\n", array_column($result['assets'] ?? array(), 'content'));
$assert(1 === preg_match('/([^{}]+)\{margin-left:auto !important;margin-right:auto !important\}/', $css, $centred), 'The automatic side margins of an inline shorthand reach the stylesheet.');
$assert(str_contains($centred[1], ':not([data-blocks-engine-capture-selected-document="mobile"])'), 'They stop on the device that drops them.');
$assert(1 === preg_match('/<div class="[^"]*\bbox\b[^"]*" style="([^"]*)"/', (string) $result['serialized_blocks'], $box), 'The padded box keeps a style of its own.');
$padding = SourceDeclarations::parse($box[1]);
$assert('36px' === ($padding['padding-left'] ?? '') && '36px' === ($padding['padding-right'] ?? ''), 'An inline padding phones do not have stays on the block.');

fwrite(STDOUT, "Device inline geometry contract passed\n");
