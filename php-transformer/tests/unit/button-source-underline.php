<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssCascade;

// Core styles every button link `text-decoration:none`. The saved link must
// still show the line its source link showed, and no line the source did not.
// Core prints that rule before the theme on the front end and after it in the
// editor, so each case is read in both orders.

const CORE = ':root :where(.wp-element-button,.wp-block-button__link){text-decoration:none}';
const CONTROL = '.control{display:inline-flex;padding:8px;background:#222;color:#fff}';
const LINK = '<div class="host"><a class="control" href="/account">Go</a></div>';

/** The text-decoration-line the saved button link computes to. */
$line = static function (string $css, DOMElement $link, int $width, bool $hover) use (&$line): string {
    $facts = array();
    $order = 0;
    $apply = static function (string $body, array $specificity, bool $inline) use (&$facts, &$order): void {
        foreach ( CssRuleAnalyzer::declarationList($body) as [ 'name' => $name, 'value' => $value ] ) {
            if ( in_array($name, array( 'text-decoration', 'text-decoration-line' ), true) ) {
                CssCascade::apply($facts, 'line', array( 'value' => $value, 'important' => str_contains($value, '!important'), 'specificity' => $specificity, 'layer' => null, 'order' => $order++, 'inline' => $inline ));
            }
        }
    };
    (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $prelude, string $body, array $conditions) use ($link, $width, $hover, $apply): void {
        foreach ( $conditions as $condition ) {
            if ( ! CssCascade::mediaConditionApplies((string) preg_replace('/^@media\s*/', '', $condition), $width) ) {
                return;
            }
        }
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
            $parsed = CssSelectorMatcher::parse($selector);
            if ( ( $hover || ! str_contains($selector, ':hover') ) && CssSelectorMatcher::matches($link, $parsed, true)['matches'] ) {
                $apply($body, array_values(CssSelectorMatcher::specificityCounts($parsed)), false);
            }
        }
    });
    $apply($link->getAttribute('style'), array( 0, 0, 0 ), true);
    $value = $facts['line']['value'] ?? ( 'a' === $link->tagName ? 'underline' : 'none' );
    if ( 'inherit' === $value ) {
        return $link->parentNode instanceof DOMElement ? $line($css, $link->parentNode, $width, false) : 'none';
    }
    return 1 === preg_match('/underline|line-through/', $value, $match) ? $match[0] : 'none';
};

// label => [author CSS, markup, line at rest, options: line when hovered, line at 390px]
$cases = array(
    'browser default' => array( '', LINK, 'underline' ),
    'browser default with a styled line' => array( '.control{text-decoration-color:red}', LINK, 'underline' ),
    'browser default until hover' => array( 'a:hover{text-decoration:none}', LINK, 'underline', array( 'hover' => 'none' ) ),
    'type rule' => array( 'a{text-decoration:underline}', LINK, 'underline' ),
    'type rule with another line' => array( 'a{text-decoration:line-through}', LINK, 'line-through' ),
    'class rule' => array( '.control{text-decoration:underline}', LINK, 'underline' ),
    'class rule over a reset' => array( 'a{text-decoration:none}.control{text-decoration:underline}', LINK, 'underline' ),
    'inline style' => array( 'a{text-decoration:none}', str_replace('href', 'style="text-decoration:underline" href', LINK), 'underline' ),
    'inherited from an underlined host' => array( 'a{text-decoration:inherit}.host{text-decoration:underline}', LINK, 'underline' ),
    'label in an inline box' => array( '', str_replace('Go', '<span>Go</span>', LINK), 'underline' ),
    'reset on a phone only' => array( '@media (max-width:600px){a{text-decoration:none}}', LINK, 'underline', array( 'phone' => 'none' ) ),
    'underline on a phone only' => array( 'a{text-decoration:none}@media (max-width:600px){a{text-decoration:underline}}', LINK, 'none', array( 'phone' => 'underline' ) ),
    // Undecorated in the source.
    'reset' => array( 'a{text-decoration:none}', LINK, 'none' ),
    'reset longhand' => array( 'a{text-decoration-line:none}', LINK, 'none' ),
    'inherit reset' => array( 'a{text-decoration:inherit}', LINK, 'none' ),
    'universal reset' => array( '*{text-decoration:none}', LINK, 'none' ),
    'all reset' => array( 'a{all:unset}', LINK, 'none' ),
    'class reset' => array( '.control{text-decoration:none}', LINK, 'none' ),
    'reset until hover' => array( 'a{text-decoration:none}.control:hover{text-decoration:underline}', LINK, 'none', array( 'hover' => 'underline' ) ),
    // A link's line does not reach into an atomic inline box, or a button.
    'label in an inline-block' => array( '', '<div><a href="/account"><span class="control" style="display:inline-block">Go</span></a></div>', 'none' ),
    'native button' => array( '', '<div><button class="control">Go</button></div>', 'none' ),
);

$failures = array();
foreach ( $cases as $label => $case ) {
    [ $css, $html, $rest ] = $case;
    $expected = array_merge(array( 'hover' => $rest, 'phone' => $rest ), $case[3] ?? array());
    $result = (new HtmlTransformer())->transform('<style>' . CONTROL . $css . '</style>' . $html)->toArray();
    $sheet = implode("\n", array_column($result['assets'], 'content'));
    $dom = new DOMDocument();
    @$dom->loadHTML('<html><body>' . $result['serialized_blocks'] . '</body></html>');
    $link = (new DOMXPath($dom))->query('//*[contains(@class,"wp-block-button__link")]')->item(0);
    if ( ! $link instanceof DOMElement ) {
        $failures[] = "{$label}: no core/button link";
        continue;
    }
    foreach ( array( 'front end' => CORE . $sheet, 'editor' => $sheet . CORE ) as $order => $styles ) {
        foreach ( array( 'rest' => array( $rest, 1440, false ), 'hover' => array( $expected['hover'], 1440, true ), 'phone' => array( $expected['phone'], 390, false ) ) as $state => [ $want, $width, $hover ] ) {
            $actual = $line($styles, $link, $width, $hover);
            if ( $want !== $actual ) {
                $failures[] = "{$label}, {$order}, {$state}: expected {$want}, got {$actual}";
            }
        }
    }
}

if ( array() !== $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo 'Button source underline: ' . count($cases) . " cases passed\n";
