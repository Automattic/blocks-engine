<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$checkbox = '<input type="checkbox" id="pick"><label for="pick">Add it</label>';
$answer = '<p class="answer">It is in</p>';
$inlineDisplay = '<p class="answer" style="display:none">It is in</p>';
$convertedNav = '<nav aria-label="Main"><input type="checkbox" id="menu-toggle"><ul><li class="menu-mobile">'
    . '<label for="menu-toggle">Menu</label><ul><li><a href="/">Home</a></li><li><a href="/about">About</a></li></ul></li></ul></nav>';
$cases = array(
    'adjacent label' => array(
        '.pick{position:absolute;opacity:0}label .answer,input:checked + label .off{display:none}input:checked + label .answer{display:inline}',
        '<input class="pick" type="checkbox" id="pick"><label for="pick"><span class="off">Add it</span><span class="answer">It is in</span></label>',
        'display:none', 'display:inline', 1,
    ),
    'general sibling' => array('.answer{display:none}input:checked ~ .answer{display:block}', $checkbox . $answer, 'display:none', 'display:block', 1),
    'radio group' => array(
        '.answer{display:none}#pick:checked ~ .answer{display:block}',
        '<input type="radio" name="choice" id="first" checked><label for="first">First</label>'
        . '<input type="radio" name="choice" id="pick"><label for="pick">Second</label>' . $answer,
        'display:none', 'display:block', 2,
    ),
    'has with bare checked' => array('.answer{display:none}.widget:has(:checked) .answer{display:block}', $checkbox . $answer, 'display:none', 'display:block', 1),
    'has with visibility' => array('.answer{visibility:hidden}.widget:has(input:checked) .answer{visibility:visible;color:green}', $checkbox . $answer, 'visibility:hidden', 'visibility:visible', 1),
    'has with opacity' => array('.answer{opacity:0}.widget:has(:checked) .answer{opacity:1}', $checkbox . $answer, 'opacity:0', 'opacity:1', 1),
    'shared class with hover-only copy' => array(
        '.answer{display:none}.widget:has(input:checked) .live .answer{display:block}.inert:hover .answer{display:block}',
        $checkbox . '<div class="live">' . $answer . '</div><div class="inert"><p class="answer">Hover answer</p></div>',
        'display:none', 'display:block', 1, true,
    ),
    'hover only' => array('.answer{display:none}.widget:hover .answer{display:block}', $answer, 'display:none', '', 0),
    'script only' => array('.answer{opacity:0}', $answer . '<script>document.querySelector(".answer").style.opacity = 1;</script>', 'opacity:0', '', 0),
    'checkbox dropped by navigation conversion' => array(
        '.answer{display:none}.widget:has(#menu-toggle:checked) .answer{display:block}',
        $convertedNav . $checkbox . $answer, 'display:none', '', 1,
    ),
    'inline display with general sibling' => array(
        '.pick:checked ~ .answer{display:block!important}', str_replace('<input ', '<input class="pick" ', $checkbox) . $inlineDisplay,
        'display:none', 'display:block', 1, 'inline' => true,
    ),
    'inline display with zero-specificity checked reveal' => array(
        ':where(input:checked ~ .answer){display:block!important}', $checkbox . $inlineDisplay,
        'display:none', 'display:block', 1, 'inline' => true,
    ),
    'inline visibility with general sibling' => array(
        'input:checked ~ .answer{visibility:visible!important;color:green}',
        $checkbox . '<p class="answer" style="visibility:hidden">It is in</p>',
        'visibility:hidden', 'visibility:visible', 1, 'inline' => true,
    ),
    'inline opacity with has' => array(
        '.widget:has(:checked) .answer{opacity:1!important}', $checkbox . '<p class="answer" style="opacity:0">It is in</p>',
        'opacity:0', 'opacity:1', 1, 'inline' => true,
    ),
    'inline display shared with a hover-only copy' => array(
        '.widget:has(input:checked) .live .answer{display:block!important}.inert:hover .answer{display:block}',
        $checkbox . '<div class="live">' . $inlineDisplay . '</div><div class="inert"><p class="answer" style="display:none">Hover answer</p></div>',
        'display:none', 'display:block', 1, true, 'inline' => true,
    ),
    'inline display with hover only and an unrelated checked rule' => array(
        '.widget:hover .answer{display:block}input:checked ~ .other{display:block!important}', $checkbox . $inlineDisplay,
        'display:none', '', 1, 'inline' => true,
    ),
    'inline opacity with a script only' => array(
        '', '<p class="answer" style="opacity:0">It is in</p><script>document.querySelector(".answer").style.opacity = 1;</script>',
        'opacity:0', '', 0, 'inline' => true,
    ),
    'inline display with a dropped checkbox' => array(
        '.widget:has(#menu-toggle:checked) .answer{display:block!important}', $convertedNav . $checkbox . $inlineDisplay,
        'display:none', '', 1, 'inline' => true,
    ),
);

$repairs = array('display:none' => 'display:revert!important', 'visibility:hidden' => 'visibility:visible!important', 'opacity:0' => 'opacity:1!important');
$failures = array();
foreach ($cases as $name => $case) {
    [$css, $body, $rest, $open, $inputs] = $case;
    $sharedClass = $case[5] ?? false;
    $inline = $case['inline'] ?? false;
    $html = '<!doctype html><style>' . $css . '</style><main><h1>Sample</h1><div class="widget">' . $body . '</div></main>';
    $result = (new HtmlTransformer())->transform($html, array('static_site' => true))->toArray();
    $markup = $result['serialized_blocks'];
    $css = implode("\n", array_column($result['assets'], 'content'));
    $repairsBySheet = array('engine-support' => '', 'editor-static-state' => '');
    foreach ($result['assets'] as $asset) {
        if (isset($repairsBySheet[$asset['source'] ?? ''])) {
            $repairsBySheet[$asset['source']] .= $asset['content'];
        }
    }
    if (!str_contains($markup, 'It is in') || $inputs !== substr_count($markup, '<input ') || str_contains($markup, '<input type="checkbox" id="menu-toggle"')) {
        $failures[] = "$name: unexpected content or native controls in the imported markup";
    }
    if ('' !== $open && (!str_contains($css, $rest) || !preg_match('/[^{}]*:checked[^{}]*\{[^{}]*' . preg_quote($open, '/') . '\b/', $css))) {
        $failures[] = "$name: the authored resting and checked declarations must survive";
    }
    foreach ($repairsBySheet as $sheet => $sheetCss) {
        if ($inline) {
            $restPattern = '/:where\(\.(blocks-engine-semantic-[\w-]+):not\([^{}]*:checked[^{}]*\)\)\{' . preg_quote($rest, '/') . '!important\}/';
            $hasRest = preg_match($restPattern, $sheetCss, $restMatch);
            if ('' !== $open && (!$hasRest || !preg_match('/<p class="[^"]*\b' . preg_quote($restMatch[1], '/') . '\b[^"]*">It is in/', $markup))) {
                $failures[] = "$name: $sheet must restore the inline resting declaration on the live copy";
            }
            if (('' === $open && $hasRest) || ($sharedClass && preg_match_all($restPattern, $sheetCss) > 1)) {
                $failures[] = "$name: $sheet must not restore the hiding on an inert copy";
            }
        }
        if (('' === $open) !== str_contains($sheetCss, ':root .answer{' . $repairs[$rest] . '}')) {
            $failures[] = "$name: unexpected $sheet closed-state repair for $rest";
        }
        if ($sharedClass && !preg_match('/\.answer:where\(:not\([^{}]*\.live \.answer\)\)\{display:revert!important}/', $sheetCss)) {
            $failures[] = "$name: $sheet must still repair the hover-only copy";
        }
    }
}
if (array() !== $failures) {
    throw new RuntimeException(implode("\n", $failures));
}

echo "Checked reveal stays closed: " . count($cases) . " cases passed.\n";
