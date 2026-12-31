<?php
declare(strict_types=1);

// A collapsible section whose button stands below its panel. Script turns the
// button's arrow with a class while the panel is open, and dims the button with
// another one while it holds the focus. core/details keeps all three.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\CapturedDisclosureIcon;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\WordPress\BlockValidityValidator;

$failures = 0;
$assert = static function (bool $condition, string $message, string $detail) use (&$failures): void {
    if ($condition) return;
    ++$failures;
    fwrite(STDERR, "FAIL: {$message}\n{$detail}\n");
};

$button = static fn (bool $open, string $gained = ''): string => '<button type="button" class="toggle' . $gained . '" aria-label="' . ($open ? 'less' : 'more') . '" aria-expanded="' . ($open ? 'true' : 'false') . '" ' . CaptureEvidence::COMPONENT_DISCLOSURE . '="0"><span><svg viewBox="0 0 20 20" width="20" height="20" fill="currentColor"><path d="M2 5l8 8 8-8z"/></svg></span></button>';
$panel = '<div class="collapse"><span id="t" role="button" style="display:none" aria-expanded="false" aria-controls="p"></span><div id="p" role="region" aria-labelledby="t" style="height:0;overflow:hidden"><ul><li>Answer by mail</li></ul></div></div>';
/** @return array{string, string, string} Block markup, stylesheet and block validity. */
$compile = static function (string $content, string $gained, string $turned = '.toggle.turned') use ($button): array {
    $url = 'https://example.test/plans/';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array(
        'website/index.html' => '<!doctype html><html><head><style>.plan{color:#333}.toggle{display:flex;padding:0;border:0;background:transparent;color:#333}' . $turned . ' svg{transform:rotate(180deg)}.toggle.btn--focus,.toggle:hover{opacity:var(--dim,.7)}</style></head><body><main><h1>Plans</h1><div class="plan">' . $content . '</div></main></body></html>',
        'capture-receipt.json' => (string) json_encode(array('schema' => CaptureEvidence::CAPTURE_RECEIPT_SCHEMA, 'routes' => array(array('url' => $url, 'path' => 'website/index.html')))),
        'interaction-states.json' => (string) json_encode(array('schema' => CaptureEvidence::CAPTURED_INTERACTIONS_V2_SCHEMA, 'pages' => array(array('schema' => CaptureEvidence::CAPTURED_INTERACTIONS_V2_SCHEMA, 'sourceUrl' => $url, 'components' => array(array(
            'kind' => 'disclosure', 'status' => 'captured', 'initial' => 'closed', 'selector' => 'body > button', 'panel' => 'body > div',
            'states' => array(array('id' => 'closed', 'html' => $button(false)), array('id' => 'open', 'html' => $button(true, $gained))),
        )))))),
    )))->toArray();
    $plan = $result['source_reports']['wordpress_site_plan'];
    $css = '';
    foreach ($plan['writes'] as $write) {
        if (str_ends_with((string) ($write['path'] ?? $write['target'] ?? ''), '.css') || str_contains((string) json_encode($write), 'wp-block-')) $css .= $write['canonical_payload'] ?? $write['payload']['data'] ?? '';
    }

    return array(
        implode('', array_map(static fn (array $page): string => (string) ($page['canonical_block_markup'] ?? $page['block_markup'] ?? ''), $plan['pages'])),
        $css,
        (string) (new BlockValidityValidator())->validateBlocks($result['blocks'])['status'],
    );
};
/** The declarations of the first rule whose selector ends as given. */
$rule = static fn (string $css, string $selector): string => 1 === preg_match('/\.wp-block-details\.blocks-engine-disclosure-summary-[a-f0-9]+' . preg_quote($selector, '/') . '\{([^}]*)\}/', $css, $match) ? $match[1] : '';

[$markup, $css, $validity] = $compile($panel . '<div class="foot">' . $button(false) . '</div>', ' turned btn--focus');
$assert(str_contains($markup, '<!-- wp:details') && ! str_contains($markup, '<!-- wp:html') && 'pass' === $validity, 'the section is a valid core/details', $markup);
$assert(! str_contains($markup, 'disclosure-class-'), 'the observed classes stay out of the block', $markup);
$assert('order:1' === $rule($css, '>summary') || str_contains($css, '>summary{order:1}'), 'the toggle stays below its panel', $css);
$assert(str_contains($css, '{display:flex;flex-direction:column}'), 'the section is a column', $css);
$assert(str_contains($rule($css, '[open]>summary :is(svg,img)'), 'transform:rotate(180deg)'), 'the open section turns the arrow', $css);
$assert('' === $rule($css, '[open]>summary :is(svg,img)>*'), 'the arrow keeps its own artwork', $css);
$assert('opacity:var(--dim,.7)' === str_replace(' ', '', $rule($css, '>summary:focus>.blocks-engine-summary-content-carrier')), 'the focused toggle is dimmed, the merely open one is not', $css);
$assert(! str_contains($rule($css, '[open]>summary :is(svg,img)'), '.7'), 'the open state takes nothing from the focus', $css);

// A toggle above its panel that gains no classes gets none of it.
[, $plain] = $compile('<div class="head">' . $button(false) . '</div>' . $panel, '');
$assert(! str_contains($plain, '>summary{order:1}') && ! str_contains($plain, 'summary:focus>') && '' === $rule($plain, '[open]>summary :is(svg,img)'), 'a toggle above its panel stays as it is', $plain);

// Nor does it need a class: a rule may turn the arrow by the button's own state.
[, $stated] = $compile('<div class="head">' . $button(false) . '</div>' . $panel, '', '.toggle[aria-expanded="true"]');
$assert(str_contains($rule($stated, '[open]>summary :is(svg,img)'), 'transform:rotate(180deg)'), 'the open section turns an arrow its state turns', $stated);

// Only a control the capture saw gain classes is held as one. Reading the
// states of every other toggle costs style work and finds nothing.
$body = HtmlSerialization::parseDocument('<body><button id="plain">more</button><button id="recorded">more</button></body>')->getElementsByTagName('body')->item(0);
[$other, $recorded] = iterator_to_array($body->getElementsByTagName('button'));
CapturedDisclosureIcon::attachStateClasses($recorded, array('turned'), array());
$held = CapturedDisclosureIcon::detachStateClasses($body);
$assert(1 === count($held) && ! isset($held[$other]) && array('open' => array('turned'), 'focus' => array()) === ($held[$recorded] ?? null), 'only the recorded toggle has state classes', count($held) . ' elements held');
$assert(1 === $recorded->attributes->length, 'the recorded classes leave the page', $recorded->ownerDocument->saveHTML($recorded));

if ($failures > 0) exit(1);
echo "Disclosure toggle below its panel: ok\n";
