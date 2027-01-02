<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DesignSystem;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PresetBinding;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PresetCascade;

$systemFor = static function (string $color): DesignSystem {
    $system = DesignSystem::fromUsage(array('index.html' => array(
        'schema' => DesignSystem::USAGE_SCHEMA,
        'text' => array(array('color' => $color, 'weight' => 100, 'count' => 1)),
    )));
    if (null === $system) throw new RuntimeException('Expected a design system for ' . $color);
    return $system;
};
$importantSystem = $systemFor('#111111');
$slug = $importantSystem->colorSlug('#111111');
if (null === $slug) throw new RuntimeException('The palette names #111111.');
$heading = '<!-- wp:heading {"level":3,"style":{"color":{"text":"rgb(17, 17, 17)"}}} --><h3 class="wp-block-heading has-text-color" style="color:rgb(17, 17, 17)">Kracht</h3><!-- /wp:heading -->';
$paragraph = '<!-- wp:paragraph {"className":"lead","style":{"color":{"text":"rgb(17, 17, 17)"}}} --><p class="lead has-text-color" style="color:rgb(17, 17, 17)">Copy</p><!-- /wp:paragraph -->';

$compoundSystem = $systemFor('#2a493b');
$compoundSlug = $compoundSystem->colorSlug('#2a493b');
$compound = ':where(.blocks-engine-role-richtext.blocks-engine-subject.blocks-engine-subject-class-1):not(.be-c-0){color:#6c757d!important}';
$group = static fn(string $classes): string => '<!-- wp:group {"className":"' . $classes . '","style":{"color":{"text":"#2A493B"}}} --><div class="wp-block-group has-text-color ' . $classes . '" style="color:#2A493B"><!-- wp:paragraph --><p>Card</p><!-- /wp:paragraph --></div><!-- /wp:group -->';

// #6763: contextual rules that outrank the added preset class keep painting
// wherever they match. Lower or equal specificity still needs the guard.
$outranks = array('contains' => array('"textColor":"' . $slug . '"', 'has-' . $slug . '-color'), 'omits' => array('rgb(17, 17, 17)'), 'totalRefusals' => 0);
$guarded = array('unchanged' => true, 'importantRefusals' => 1);
$restated = array('contains' => array('"text":"var:preset|color|' . $slug . '"', 'style="color:var(--wp--preset--color--' . $slug . ')"'), 'omits' => array('rgb(17, 17, 17)', '"textColor"'), 'totalRefusals' => 0);

// Style readers and bare important type rules must match the actual link,
// not just a class shared by a different element.
$linkSystem = $systemFor('#116dff');
$button = '<!-- wp:button {"className":"blocks-engine-subject","style":{"color":{"text":"#116dff"}}} --><div class="wp-block-button blocks-engine-subject"><a class="wp-block-button__link has-text-color wp-element-button" style="color:#116dff">Continue</a></div><!-- /wp:button -->';
$projectedSpanReader = '.note :is(span:not(:where(.wp-block-navigation-item__label,.blocks-engine-subject:not(.blocks-engine-subject-tag-span))),:where(.blocks-engine-subject-tag-span))[style*=color]{color:var(--note-color,currentColor)!important}';
$spanSubjectButton = '<!-- wp:button {"className":"blocks-engine-subject blocks-engine-subject-tag-span","style":{"color":{"text":"#116dff"}}} --><div class="wp-block-button blocks-engine-subject blocks-engine-subject-tag-span"><a class="wp-block-button__link has-text-color wp-element-button" style="color:#116dff">Continue</a></div><!-- /wp:button -->';
$linkVariable = array('contains' => array('color:var(--wp--preset--color--'), 'omits' => array('color:#116dff', '"textColor"'));
$bindings = array();
foreach (array(
    'contextual heading rule outranks' => array($heading, $importantSystem, '.booking h3{color:#fff!important}', $outranks),
    'contextual where/not rule outranks' => array($paragraph, $importantSystem, '.booking :where(.lead,.label):not(be-t-0){color:#fff!important}', $outranks),
    'compound in selector list outranks' => array($paragraph, $importantSystem, 'h3#title,p.lead.intro{color:#fff!important}', $outranks),
    'bare heading rule needs guard' => array($heading, $importantSystem, 'h3{color:#fff!important}', $guarded),
    'zero-specificity context needs guard' => array($heading, $importantSystem, ':where(.booking) h3{color:#fff!important}', $guarded),
    'equal-specificity class needs guard' => array($paragraph, $importantSystem, '.lead{color:#fff!important}', $guarded),
    // A rule that restates the block's own colour hides nothing: the block
    // names the preset inline, in the literal's cascade slot. Every such
    // rule has to paint that token.
    'restated colour binds inline' => array($paragraph, $importantSystem, '@media (max-width:600px){.lead{color:#111!important}}', $restated),
    'restated through a root property binds inline' => array($paragraph, $importantSystem, ':root{--ink:#111111}.lead{color:var(--ink)!important}', $restated),
    'one of two rules paints another colour' => array($paragraph, $importantSystem, '.lead{color:#111!important}@media (max-width:600px){.lead{color:#fff!important}}', $guarded),
    'a keyword is not the token' => array($paragraph, $importantSystem, '.lead{color:inherit!important}', $guarded),
    'a restated colour keeps its style reader guard' => array($paragraph, $importantSystem, '.lead{color:#111!important}.lead[style*="color:rgb(17"]{font-weight:700}', array('unchanged' => true)),
    'partial compound subject binds' => array($group('blocks-engine-role-semantic blocks-engine-subject'), $compoundSystem, $compound, array('contains' => array('"textColor":"' . $compoundSlug . '"'), 'omits' => array('#2A493B'))),
    'whole compound subject needs guard' => array($group('blocks-engine-role-richtext blocks-engine-subject blocks-engine-subject-class-1'), $compoundSystem, $compound, $guarded),
    'span style reader does not guard link' => array($button, $linkSystem, 'span.blocks-engine-subject[style*="color"]{color:red}', array('contains' => array('"textColor":'), 'omits' => array('color:#116dff'))),
    'anchor presence reader keeps the link color inline' => array($button, $linkSystem, 'a.blocks-engine-subject[style*="color"]{color:red}', $linkVariable),
    // A reader of another `*-color` property does not read the text colour.
    'border colour style reader does not guard link' => array($button, $linkSystem, 'a.blocks-engine-subject:not([style*="border-color"]):not([style*="border-top-color"]){border-color:revert!important}', array('contains' => array('"textColor":'), 'omits' => array('color:#116dff'))),
    // A projected span style reader names its subject through :is() and
    // :not(:where(...)) alternatives; classes it excludes or offers as an
    // alternative are not ones every subject carries.
    'projected span style reader does not guard link' => array($button, $linkSystem, $projectedSpanReader, array('contains' => array('"textColor":'), 'omits' => array('color:#116dff'))),
    'projected span presence reader keeps its subject color inline' => array($spanSubjectButton, $linkSystem, $projectedSpanReader, $linkVariable),
    'span important rule does not guard link' => array($button, $linkSystem, 'span{color:red!important}', array('omits' => array('color:#116dff'))),
    'anchor important rule guards link' => array($button, $linkSystem, 'a{color:red!important}', array('contains' => array('color:#116dff'))),
) as $name => [$markup, $system, $css, $expected]) {
    $assert = static function (bool $condition, string $message) use ($name, $css): void {
        if (!$condition) throw new RuntimeException($name . ': ' . $message . ' Rule: ' . $css);
    };
    $binding = $bindings[spl_object_id($system)][$css] ??= new PresetBinding($system, array(array('kind' => 'css', 'content' => $css)));
    $bound = $binding->bind($markup);
    foreach ($expected['contains'] ?? array() as $fragment) {
        $assert(str_contains($bound, $fragment), 'Missing markup fragment ' . $fragment);
    }
    foreach ($expected['omits'] ?? array() as $fragment) {
        $assert(!str_contains($bound, $fragment), 'Unexpected markup fragment ' . $fragment);
    }
    if ($expected['unchanged'] ?? false) {
        $assert($bound === $markup, 'The guarded markup must keep its literal unchanged.');
    }
    if (isset($expected['importantRefusals'])) {
        $assert($expected['importantRefusals'] === $binding->refusals(array($markup))['important'], 'Unexpected important refusal count.');
    }
    if (isset($expected['totalRefusals'])) {
        $assert($expected['totalRefusals'] === array_sum($binding->refusals(array($markup))), 'Unexpected total refusal count.');
    }
}

// #8402: candidate selection must cover both the original and bound tag,
// while an undecidable reader still uses the original conservative checks.
$reader = '[style*="color:red"]';
$carrierState = ':where(mark[style*="--blocks-engine-richtext-marker:a;"],[data-blocks-engine-richtext-marker="a"]):hover';
foreach (array(
    'new preset class' => array('.has-accent' . $reader, '<p>', 'lead', array('has-accent'), true, 'style_selector'),
    'unknown start tag cannot match new class' => array('.has-accent' . $reader, '<p>', 'lead', array('has-accent'), false, null),
    'id represented by anchor class' => array('#anchor' . $reader, '<p>', 'blocks-engine-editor-anchor-anchor', array(), true, 'style_selector'),
    'alternative with no required token' => array(':is(.other,[data-copy])' . $reader, '<p data-copy="">', 'lead', array(), true, 'style_selector'),
    'second required-token alternative' => array(':is(.other,.lead)' . $reader, '<p>', 'lead', array(), true, 'style_selector'),
    'structural fallback keeps original type guard' => array('span.lead:first-child' . $reader, '<p>', 'lead', array(), true, null),
    'structural fallback keeps original exclusions' => array('.lead:first-child:not(.excluded)' . $reader, '<p>', 'lead', array('excluded'), true, null),
    'unsupported exact attribute falls back' => array('p.lead[data-mode="wide"]' . $reader, '<p>', 'not-lead', array(), true, 'style_selector'),
    // The guard blocks the elements whose style text is read, wherever their compound stands.
    'ancestor style reader leaves other elements' => array('.other' . $reader . ' span', '<p>', 'lead', array(), true, null),
    'ancestor style reader guards its ancestor' => array('.lead' . $reader . ' span', '<p>', 'lead', array(), true, 'style_selector'),
    'unnamed ancestor style reader is universal' => array($reader . ' span', '<p>', 'lead', array(), true, 'style_selector'),
    'nested ancestor style reader leaves other elements' => array(':root :is(.other:is(' . $reader . ',[style*="color: red"])>a,:where(.item)' . $reader . '>button.other)>svg', '<li>', 'lead', array(), true, null),
    'nested ancestor style reader guards its ancestor' => array(':root :is(.other' . $reader . '>a,:where(.lead):is(' . $reader . ',[style*="color: red"])>button.other)>svg', '<li>', 'lead', array(), true, 'style_selector'),
    'nested ancestor style reader without a start tag' => array(':root :is(.other>a,:where(.lead)' . $reader . '>button)>svg', '<li>', 'lead', array(), false, 'style_selector'),
    'unnamed nested ancestor style reader is universal' => array(':root :is(.other' . $reader . '>a,' . $reader . '>button)>svg', '<p>', 'lead', array(), true, 'style_selector'),
    'negated ancestor style reader guards its ancestor' => array('span:not(.lead' . $reader . ' *)', '<p>', 'lead', array(), true, 'style_selector'),
    'relational style reader guards the related element' => array('.other:has(>.lead' . $reader . ')', '<p>', 'lead', array(), true, 'style_selector'),
    'unreadable function around a style reader is universal' => array('.other:nth-child(1 of ' . $reader . ') span', '<p>', 'lead', array(), true, 'style_selector'),
    'memo distinguishes a present attribute' => array('.lead[data-copy]' . $reader, '<p data-copy="">', 'lead', array(), true, 'style_selector'),
    // A carrier's state rule names any tag by the carrier attribute, which only inline elements hold.
    'carrier state leaves a block' => array($carrierState, '<div>', 'lead', array(), true, null),
    'carrier state leaves a block without a start tag' => array($carrierState, '<nav>', 'lead', array(), false, null),
    'carrier state leaves another carrier' => array($carrierState, '<span data-blocks-engine-richtext-marker="b">', 'lead', array(), true, null),
    'carrier state guards its carrier' => array($carrierState, '<span data-blocks-engine-richtext-marker="a">', 'lead', array(), true, 'state_variant'),
    'carrier state guards an inline element without a start tag' => array($carrierState, '<span>', 'lead', array(), false, 'state_variant'),
    'state refusal takes precedence' => array('.lead:hover' . $reader, '<p>', 'lead', array(), true, 'state_variant'),
) as $name => [$selector, $tag, $classes, $added, $known, $expectedReason]) {
    $cascade = new PresetCascade(array());
    $cascade->indexRule($selector, 'color:red');
    $cascade->safe('color', $cascade->tagTokens('<p>', $classes, $known), $added);
    // Run twice so the same case also checks a warm memo.
    for ($i = 0; $i < 2; $i++) {
        $reason = 'initial';
        $safe = $cascade->safe('color', $cascade->tagTokens($tag, $classes, $known), $added, reason: $reason);
        if ($expectedReason !== $reason || (null === $expectedReason) !== $safe) {
            throw new RuntimeException($name . ': Unexpected style-text decision: ' . var_export(array($safe, $reason), true));
        }
    }
}
$cascade = new PresetCascade(array());
$cascade->indexRule('.lead[style*="color"]', 'color:red');
$tokens = $cascade->tagTokens('<p>', 'lead', true);
if (!$cascade->safe('color', $tokens, array(), staysInline: true) || $cascade->safe('color', $tokens, array(), staysInline: true, addsDeclaration: true)) {
    throw new RuntimeException('An inline preset may keep a presence test true, but may not add the tested declaration.');
}
$cascade->indexRule('.lead[style$="color"]', 'font-weight:700');
if ($cascade->safe('color', $tokens, array(), staysInline: true)) {
    throw new RuntimeException('A suffix test reads the end of a value, not the presence of a declaration.');
}
$cascade = new PresetCascade(array());
$cascade->indexRule('.lead[style*="color"]' . $reader, 'color:red');
if ($cascade->safe('color', $tokens, array(), staysInline: true) || !$cascade->safe('color', $tokens, array(), preservesStyleText: true)) {
    throw new RuntimeException('A value test still blocks inline binding unless the style text is preserved.');
}

// Unrelated readers must not reach the matcher, and a stream of distinct
// start tags must not make the run-local match memo grow with the site.
$cascade = new PresetCascade(array());
$cascade->indexRule('.lead' . $reader, 'color:red');
for ($i = 0; $i < 64; $i++) $cascade->indexRule('.unrelated-' . $i . $reader, 'color:red');
$memo = new ReflectionProperty(PresetCascade::class, 'styleReaderMemo');
$cascade->safe('color', $cascade->tagTokens('<p>', 'absent', true), array());
if (array() !== $memo->getValue($cascade)) throw new RuntimeException('Unrelated style readers reached the matcher.');
for ($i = 0; $i < 4096; $i++) {
    if ($cascade->safe('color', $cascade->tagTokens('<p data-copy="' . $i . '">', 'lead', true), array())) {
        throw new RuntimeException('Memo eviction must not change the binding decision.');
    }
}
$memoSize = count($memo->getValue($cascade));
if (0 === $memoSize || $memoSize > 2048) throw new RuntimeException('Expected a populated but bounded style reader memo.');

// #7227: a projected hover rule names its own control's wrapper; it must
// not count as a hover colour for other button links.
$html = '<html><head><link rel="stylesheet" href="s.css"></head><body><main><section>'
    . '<div class="text-center"><p>Still have questions?</p><a class="inline-flex rounded-md bg-primary px-6 py-2 text-cream hover:bg-primary/90" href="/contact">Contact Us</a></div>'
    . '<div class="text-center"><a class="inline-flex rounded-md bg-white px-6 py-2 text-ink hover:text-primary" href="/menu">See menu</a></div>'
    . '</section></main></body></html>';
$css = 'body{color:#15281f;background:#faf8f5}a{color:inherit;text-decoration:inherit}.text-center{text-align:center}'
    . '.inline-flex{display:inline-flex}.rounded-md{border-radius:10px}.px-6{padding-left:1.5rem;padding-right:1.5rem}.py-2{padding-top:.5rem;padding-bottom:.5rem}'
    . '.bg-primary{background-color:#1c362b}.bg-white{background-color:#ffffff}.text-cream{color:#faf8f5}.text-ink{color:#15281f}'
    . '.hover\:bg-primary\/90:hover{background-color:rgb(28 54 43 / .9)}.hover\:text-primary:hover{color:#1c362b}';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    array('path' => 'index.html', 'content' => $html),
    array('path' => 's.css', 'content' => $css),
)))->toArray();
$markup = implode('', array_column($result['source_reports']['wordpress_site_plan']['pages'], 'canonical_block_markup'));
$buttons = array();
preg_match_all('/<!-- wp:button (\{.*?\}) -->\s*<div[^>]*>\s*<a ([^>]*)>([^<]*)<\/a>/s', $markup, $matches, PREG_SET_ORDER);
foreach ($matches as $match) $buttons[$match[3]] = array(json_decode($match[1], true, 512, JSON_THROW_ON_ERROR), $match[2]);
foreach (array(
    'Contact Us' => array(true, 'A link without a hover colour owns its class text colour natively.'),
    'See menu' => array(false, 'A link with a hover colour keeps its text colour class-owned.'),
) as $text => [$native, $expectation]) {
    if (!isset($buttons[$text])) throw new RuntimeException($text . ': Missing button block: ' . $markup);
    [$attrs, $link] = $buttons[$text];
    $hasTextColorClass = $native ? 1 === preg_match('/class="[^"]*\bhas-text-color\b/', $link) : str_contains($link, 'has-text-color');
    if ($native !== isset($attrs['textColor']) || $native !== $hasTextColorClass) {
        throw new RuntimeException($text . ': ' . $expectation . ' Markup: ' . $markup);
    }
}

// #7771: accordion headings bind exact typography presets through the same
// cascade-safe primitive as wrapper blocks; a family the heading element
// default already provides is dropped rather than pinned.
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    array('path' => 'index.html', 'content' => (string) file_get_contents(dirname(__DIR__) . '/fixtures/accordion-summary-preset-binding.html')),
)))->toArray()['source_reports']['wordpress_site_plan'];
$theme = array();
foreach ($plan['writes'] as $write) if ('theme.json' === $write['target_path']) $theme = json_decode($write['payload']['data'], true, 512, JSON_THROW_ON_ERROR);
$sizeSlug = array_search('16px', array_column($theme['settings']['typography']['fontSizes'] ?? array(), 'size', 'slug'), true);
$familySlug = array_search('Arial,sans-serif', array_column($theme['settings']['typography']['fontFamilies'] ?? array(), 'fontFamily', 'slug'), true);
if (!is_string($sizeSlug) || !is_string($familySlug) || 'var:preset|font-family|' . $familySlug !== ($theme['styles']['elements']['heading']['typography']['fontFamily'] ?? null)) {
    throw new RuntimeException('accordion headings: the reduced page needs a 16px size preset and an Arial heading default: ' . json_encode($theme));
}
$markup = implode('', array_column($plan['pages'], 'canonical_block_markup'));
preg_match_all('/<!-- wp:accordion-heading (\{.*?\}) --><h3 ([^>]*)>/', $markup, $matches, PREG_SET_ORDER);
if (3 !== count($matches)) throw new RuntimeException('accordion headings: every summary becomes an accordion heading: ' . $markup);
foreach ($matches as [, $json, $tag]) {
    $attrs = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    $typography = $attrs['style']['typography'] ?? array();
    if ($sizeSlug !== ($attrs['fontSize'] ?? null) || isset($typography['fontSize']) || !str_contains($tag, 'has-' . $sizeSlug . '-font-size') || str_contains($tag, 'font-size:')) {
        throw new RuntimeException('accordion headings: the 16px literal binds to the ' . $sizeSlug . ' size preset: ' . $json . ' ' . $tag);
    }
    if (isset($typography['fontFamily']) || isset($attrs['fontFamily']) || str_contains($tag, 'font-family')) {
        throw new RuntimeException('accordion headings: the family the heading element provides is not pinned: ' . $json . ' ' . $tag);
    }
    if ('600' !== ($typography['fontWeight'] ?? null) || !str_contains($tag, 'font-weight:600')) {
        throw new RuntimeException('accordion headings: the weight without a preset stays authored: ' . $json . ' ' . $tag);
    }
}

echo "Preset binding selector and cascade cases passed.\n";
