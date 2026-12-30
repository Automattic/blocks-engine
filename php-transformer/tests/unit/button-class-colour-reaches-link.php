<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DesignSystem;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PresetBinding;

// A button drops the text colour its class paints, so its hover colour shows.
// That is only true where a delivered rule paints the button's own link: a rule
// left for other elements, or for other controls, would leave it link-coloured.
$system = DesignSystem::fromUsage(array('index.html' => array(
    'schema' => DesignSystem::USAGE_SCHEMA,
    'text' => array(array('color' => '#0d47a1', 'weight' => 100, 'count' => 1)),
))) ?? throw new RuntimeException('Expected a design system.');
$subject = EngineMarker::subjectClassClass('btn');
$classes = "blocks-engine-control-one-0 blocks-engine-role-control blocks-engine-subject $subject";
$button = '<!-- wp:button {"className":"' . $classes . '","style":{"color":{"text":"#212529"}}} --><div class="wp-block-button ' . $classes . '"><a class="wp-block-button__link has-text-color wp-element-button" style="color:#212529">Go</a></div><!-- /wp:button -->';
$link = '>:where(.wp-block-button__link):not(be-t-0)';
$hover = ".$subject:where(.blocks-engine-role-control.blocks-engine-subject)>:where(.wp-block-button__link):hover:not(be-t-0){color:#000}";
foreach (array(
    'a rule that excludes controls' => array('.btn:not(:where(.blocks-engine-role-control)){color:#212529}', false),
    'a rule naming another control' => array(".btn,:where(.blocks-engine-control-two-0):not(.be-c-0)$link{color:#212529}", false),
    'a rule naming this control' => array(".btn,:where(.blocks-engine-control-two-0,.blocks-engine-control-one-0):not(.be-c-0)$link{color:#212529}", true),
    'a rule on its subject class' => array(".btn,.$subject:where(.blocks-engine-role-control.blocks-engine-subject)$link{color:#212529}", true),
    'a rule painting its link another colour' => array(".btn{color:#212529}:where(.blocks-engine-role-control):not(.be-c-0)$link{color:#0055ff}", false),
    'a rule for a hovered link only' => array(".btn{color:#212529}.$subject>:where(.wp-block-button__link):hover:not(be-t-0){color:#212529}", false),
) as $case => [$css, $drops]) {
    $bound = (new PresetBinding($system, array(array('kind' => 'css', 'content' => $css . $hover))))->bind($button);
    if ($drops === str_contains($bound, 'color:#212529')) throw new RuntimeException("$case: the button must " . ($drops ? 'leave its colour to the class.' : 'keep its own colour.'));
}

// The restated class rule steps aside for a text colour on the link. A border
// or background colour contains the same text and is none.
$site = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<!doctype html><link rel="stylesheet" href="style.css"><main><p>Intro</p><div><button class="btn" type="button">Go</button></div></main>',
    'style.css' => '.btn{padding:6px 12px;border:1px solid #cccccc;background:#fff;color:#212529}.btn:hover{color:#ff0000}',
)))->toArray()['source_reports']['compiled_site'];
$dom = new DOMDocument();
@$dom->loadHTML('<?xml encoding="utf-8"?><html><body>' . $site['pages'][0]['block_markup'] . '</body></html>');
$element = (new DOMXPath($dom))->query('//*[contains(@class, "wp-block-button__link")]')->item(0);
if (!$element instanceof DOMElement) throw new RuntimeException('Compiled page has no button.');
$element->setAttribute('class', 'wp-block-button__link wp-element-button');
$paints = static function (string $style) use ($element, $site): bool {
    $element->setAttribute('style', $style);
    $hit = false;
    foreach ($site['assets'] as $asset) {
        if ('css' !== $asset['kind']) continue;
        (new CssStylesheetTransformer())->visitStyleRules($asset['content'], static function (string $prelude, string $body) use (&$hit, $element): void {
            if (!in_array('color', array_column(CssRuleAnalyzer::declarationList($body), 'name'), true)) return;
            foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $arm) {
                if (str_contains($arm, ':not(.has-text-color)') && !str_contains($arm, ':hover')) $hit = $hit || CssSelectorMatcher::matches($element, CssSelectorMatcher::parse($arm))['matches'];
            }
        });
    }
    return $hit;
};
foreach (array('' => true, 'border-top-color:#cccccc;background-color:#fff' => true, 'color:#111' => false, 'border-top-color:#cccccc;color:#111' => false, 'width:9px; color:#111' => false) as $style => $expected) {
    if ($expected !== $paints($style)) throw new RuntimeException("The restated text colour must " . ($expected ? 'paint' : 'yield to') . " a link styled \"$style\".");
}
echo "Button class colour reaches its link passed\n";
