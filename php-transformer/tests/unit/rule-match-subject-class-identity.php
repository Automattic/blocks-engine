<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ChromeIdentity;

// A header compiled on one route and not on another: the compiled copy wears
// rule-match classes, and the engine restates each class of a lowered element
// as a subject class, on the element itself (a highlighted span) or on the
// wrapper it adds (a link lowered into a buttons block). Reduced from a real
// import where the front page's and one other route's header differed from
// the rest by these subject classes alone. They are part of the per-route
// compilation, so both copies are the same chrome.
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$subject = static fn(string $class): string => EngineMarker::subjectClassClass($class);
$copy = static function (array $span, array $wrapper, array $link) use ($subject): string {
    $spanClasses = implode(' ', array_merge(array('brand-mark', 'blocks-engine-subject', $subject('brand-mark')), $span));
    return '<!-- wp:paragraph {"className":"brand"} --><p class="brand"><mark class="' . $spanClasses . '" role="none">Example</mark> Studio</p><!-- /wp:paragraph -->'
        . '<!-- wp:buttons {"className":"' . implode(' ', array_merge(array('blocks-engine-subject', $subject('cta')), $wrapper)) . '"} --><div class="wp-block-buttons ' . implode(' ', array_merge(array('blocks-engine-subject', $subject('cta')), $wrapper)) . '">'
        . '<!-- wp:button {"className":"' . implode(' ', array_merge(array('cta'), $link)) . '"} --><div class="wp-block-button ' . implode(' ', array_merge(array('cta'), $link)) . '"><a class="wp-block-button__link" href="/contact/">Contact</a></div><!-- /wp:button --></div><!-- /wp:buttons -->';
};
$compiled = $copy(array('be-m-0a1b2c3d4e', $subject('be-m-0a1b2c3d4e')), array($subject('be-m-5f6a7b8c9d')), array('be-m-5f6a7b8c9d'));
$authored = $copy(array(), array(), array());
$assert(ChromeIdentity::withoutRuleMatchClasses($compiled) === ChromeIdentity::withoutRuleMatchClasses($authored), "Copies that differ only by rule-match classes and their subject classes are the same chrome:\n" . ChromeIdentity::withoutRuleMatchClasses($compiled) . "\n" . ChromeIdentity::withoutRuleMatchClasses($authored));
// A subject class restating an authored class stays.
$assert(str_contains(ChromeIdentity::withoutRuleMatchClasses($compiled), $subject('brand-mark')), 'The subject class of an authored class stays.');

// A block attribute can also hold a source class list (`class`, as the control
// box keeps it) or source markup (inline SVG artwork). Both carry the same
// per-route classes. Reduced from a real import where nine product pages kept
// their own copy of the header the other pages share.
$stored = static function (string $compiled): string {
    $svg = '<svg class="star-field" width="100%"><circle class="twinkle' . $compiled . '" r="1"></circle><path' . ('' === $compiled ? '' : ' class="' . trim($compiled) . '"') . ' d="M0 0"></path></svg>';
    $json = static fn(array $attrs): string => (string) json_encode($attrs, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_QUOT | JSON_HEX_AMP);
    return '<!-- wp:example/svg-artwork ' . $json(array('svg' => $svg, 'title' => 'be-m- notes')) . ' /-->'
        . '<!-- wp:group ' . $json(array('className' => 'toggle' . $compiled, 'metadata' => array('blocksEngineControlBox' => array('class' => 'toggle' . $compiled, 'aria-hidden' => 'true')))) . ' --><div class="wp-block-group toggle' . $compiled . '"></div><!-- /wp:group -->';
};
$clean = ChromeIdentity::withoutRuleMatchClasses($stored(' be-m-0a1b2c3d4e be-m-5f6a7b8c9d'));
$assert($clean === ChromeIdentity::withoutRuleMatchClasses($stored('')), "Rule-match classes in stored class lists and stored markup are per-route too:\n" . $clean . "\n" . $stored(''));
$assert(str_contains($clean, 'twinkle') && str_contains($clean, 'star-field') && str_contains($clean, '"class":"toggle"'), 'Authored classes in stored values stay.');
$assert(ChromeIdentity::withoutRuleMatchClasses($stored(' be-m-0a1b2c3d4e')) !== ChromeIdentity::withoutRuleMatchClasses(str_replace('twinkle', 'steady', $stored(''))), 'Artwork whose authored classes differ stays different.');
echo "rule-match-subject-class-identity: ok\n";
