<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

/**
 * Submit buttons a rule finds through an ancestor reach their link through one
 * carrier each.
 * The delivered author sheet spells their guarded link selector once; carriers
 * whose guards or specificity differ keep their own, and every button keeps
 * the declarations that win on it.
 */

$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };

$input = '<input type="text" class="field" data-blocks-engine-capture-native-control-state="' . htmlspecialchars((string) json_encode(array(
    'version' => 1, 'kind' => 'input', 'rendered' => false, 'type' => 'text', 'value' => '', 'defaultValue' => '', 'checked' => false, 'defaultChecked' => false, 'indeterminate' => false,
)), ENT_QUOTES) . '">';

// `lists`: how many carriers each link arm of the rule holding `declaration`
// names, one entry per arm. `winners`: the value of `property` on each button.
$cases = array(
    'carriers sharing guards and specificity share one selector' => array(
        'css' => 'main .s{line-height:16px}main .a{padding:4px}main .b{padding:6px}main .c{padding:8px}', 'buttons' => array('s a', 's b', 's c'),
        'declaration' => 'line-height:16px', 'lists' => array(3), 'property' => 'line-height', 'winners' => array('16px', '16px', '16px'),
    ),
    'a later rule still wins on the carriers it names' => array(
        'css' => 'main .s{padding:4px}main .t{padding:9px}main .u{padding:5px}', 'buttons' => array('s', 's t', 'u', 't u'),
        // `.u` always wins on the last button's carrier, so the second, stronger arm leaves it out.
        'declaration' => 'padding:9px', 'lists' => array(2, 1), 'property' => 'padding', 'winners' => array('4px', '9px', '5px', '5px'),
    ),
    'a more specific carrier stays separate and still wins' => array(
        'css' => 'main .s{line-height:16px}.w .t{line-height:16px}main .a{line-height:20px}main .b{padding:6px}', 'buttons' => array('s', 's a', 't', 't a b'),
        // `.a` wins on two of them, so the stronger arm of `main .s` names one carrier.
        'declaration' => 'line-height:16px', 'lists' => array(2, 1, 2, 2), 'property' => 'line-height', 'winners' => array('16px', '20px', '16px', '16px'),
    ),
    'carriers with different state guards stay separate' => array(
        'css' => 'main .s:hover{color:red}main .t:focus{color:red}', 'buttons' => array('s', 't'),
        'declaration' => 'color:red', 'lists' => array(1, 1, 1, 1), 'property' => 'color', 'winners' => array(null, null),
    ),
    'a lone carrier keeps its rule' => array(
        'css' => 'main .s{padding:4px}', 'buttons' => array('s'),
        'declaration' => 'padding:4px', 'lists' => array(1, 1), 'property' => 'padding', 'winners' => array('4px'),
    ),
);

$carrier = '/\.(blocks-engine-control-[a-f0-9]{12}-\d+)/';
foreach ($cases as $name => $case) {
    $html = '<!doctype html><html><head><style>.field{border:1px solid #999}' . $case['css'] . '</style></head><body><main class="w">';
    foreach ($case['buttons'] as $index => $classes) $html .= '<form>' . $input . '<button type="submit" class="' . $classes . '">Send ' . $index . '</button></form>';
    $compiled = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html . '</main></body></html>')));
    $plan = (new WordPressSitePlan())->fromResult($compiled);
    $css = implode('', array_column(array_filter($plan['assets'], static fn (array $asset): bool => 'inline-style' === ($asset['source'] ?? null)), 'content'));

    $rules = array();
    (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $prelude, string $body) use (&$rules): void {
        $rules[] = array(CssStylesheetTransformer::splitSelectorList($prelude) ?? array(), $body);
    });
    $lists = array();
    foreach ($rules as [$arms, $body]) {
        if (!str_contains($body, $case['declaration'])) continue;
        foreach ($arms as $arm) if (preg_match_all($carrier, $arm, $matches)) $lists[] = count($matches[1]);
    }
    $assert($case['lists'] === $lists, $name . ': carriers per link arm are ' . json_encode($lists) . ' in ' . $css);

    // Resolve the sheet on each button's carrier as the plan declares it.
    $winners = array();
    foreach ($plan['runtime_declarations'][0]['payload']['entities'] as $form) {
        $dom = new DOMDocument();
        $dom->loadHTML('<div class="blocks-engine-role-control ' . implode(' ', end($form['controls'])['control_carrier_classes']) . '"><button class="wp-block-button__link">Send</button></div>');
        $link = $dom->getElementsByTagName('button')->item(0);
        $best = -1;
        $value = null;
        foreach ($rules as [$arms, $body]) {
            $declared = CssRuleAnalyzer::declarations($body, array($case['property']))[0]['value'] ?? null;
            if (null === $declared) continue;
            foreach ($arms as $arm) {
                $parsed = CssSelectorMatcher::parse($arm);
                $weight = CssSelectorMatcher::specificity($parsed);
                if ($weight >= $best && CssSelectorMatcher::matches($link, $parsed)['matches']) [$best, $value] = array($weight, $declared);
            }
        }
        $winners[] = $value;
    }
    $assert($case['winners'] === $winners, $name . ': winning ' . $case['property'] . ' is ' . json_encode($winners));
}

echo "button link shared guard arms ok\n";
