<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleTree;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;

// Tag, fixed paint, sizes by breakpoint, paint by breakpoint, optional editor
// style, and whether to expect neutral mark defaults (where checked).
$cases = array(
    'issue reproduction in px' => array('span', 'color:#666', array('' => '14px', '760' => '12px'), array(), null),
    'rem at two breakpoints' => array('span', 'color:#666', array('' => '.875rem', '760' => '.75rem', '500' => '.625rem'), array(), null),
    'clamp with responsive color and weight' => array('span', '', array('' => 'clamp(12px,2vw,14px)', '760' => '12px'), array('' => array('color' => '#666', 'font-weight' => '400'), '760' => array('color' => '#444', 'font-weight' => '600')), null),
    'small keeps its type rules' => array('small', 'color:#666', array('' => '14px', '760' => '12px'), array(), null),
    'time keeps its type rules' => array('time', 'color:#666', array('' => '14px', '760' => '12px'), array(), null),
    'fixed size still works' => array('span', 'color:#666', array('' => '14px'), array(), null),
    'editor inline size still wins' => array('span', '', array('' => '14px', '760' => '12px'), array('' => array('color' => '#666', 'font-weight' => '400'), '760' => array('color' => '#444', 'font-weight' => '600')), 'font-size:16px'),
    'phone-only color' => array('span', '', array('' => '14px'), array('760' => array('color' => '#c00')), null, true),
    'phone-only weight' => array('span', '', array('' => '14px'), array('760' => array('font-weight' => '700')), null, true),
    'phone-only background' => array('span', '', array('' => '14px'), array('760' => array('background-color' => '#ffc')), null, true),
    'no paint rule still neutralizes the generated mark' => array('span', '', array('' => '14px'), array(), null, true),
    'phone-only paint on an already projected span' => array('span', 'margin-left:auto', array('' => '14px'), array('760' => array('color' => '#c00', 'background-color' => '#ffc')), null, true),
    'editor inline color still wins' => array('span', '', array('' => '14px', '760' => '12px'), array('760' => array('color' => '#c00')), 'color:#070', true),
    'author highlight is not neutralized' => array('mark', '', array('' => '14px'), array('760' => array('color' => '#c00')), null, false),
);

// Read only rules that actually select the saved part, not dead rules that
// happen to contain the expected declaration. These fixtures use only root
// rules and simple max-width media blocks, with no competing matching rules.
$matchingDeclarations = static function (CssRuleTree $tree, DOMElement $part, int $scope = -1) use (&$matchingDeclarations): array {
    $found = array();
    foreach ( $tree->rules($scope) as ['start' => $start, 'boundary' => $boundary, 'end' => $end] ) {
        if ( '{' !== $tree->source[$boundary] ) {
            continue;
        }
        $prelude = trim(substr($tree->source, $start, $boundary - $start));
        if ( 1 === preg_match('/^@media\s*\(max-width:\s*(\d+)px\)$/', $prelude, $media) ) {
            $found[$media[1]] = $matchingDeclarations($tree, $part, $boundary)[''] ?? array();
            continue;
        }
        foreach ( CssValueSplitter::splitTopLevel($prelude, array(',')) as $selector ) {
            if ( CssSelectorMatcher::matches($part, CssSelectorMatcher::parse(trim($selector)))['matches'] ) {
                $found[''] = array_replace($found[''] ?? array(), SourceDeclarations::parse(substr($tree->source, $boundary + 1, $end - $boundary - 1)));
                break;
            }
        }
    }
    return $found;
};

$failures = array();
foreach ( $cases as $name => $case ) {
    [$tag, $fixed, $sizes, $paint, $editor] = $case;
    $neutral = $case[5] ?? null;
    $editorStyle = SourceDeclarations::parse($editor ?? '');
    $selector = 'summary ' . $tag;
    $css = 'body{margin:0;font:18px/1.5 Georgia,serif;color:#222}main{padding:2rem}'
        . 'summary{font-size:26px;display:flex;gap:1rem;list-style:none}';
    foreach ( array_keys($sizes + $paint) as $width ) {
        $body = isset($sizes[$width]) ? 'font-size:' . $sizes[$width] : '';
        foreach ( $paint[$width] ?? array() as $property => $value ) {
            $body .= ';' . $property . ':' . $value;
        }
        if ( '' === $width ) {
            $body .= ';' . $fixed;
            if ( null === $neutral ) {
                $body = 'margin-left:auto;' . $body;
            }
        }
        $body = trim($body, ';');
        $rule = $selector . '{' . $body . '}';
        $css .= '' === $width ? $rule : '@media(max-width:' . $width . 'px){' . $rule . '}';
    }
    $style = null === $editor ? '' : ' style="' . $editor . '"';
    $html = '<style>' . $css . '</style><main><h1>Sample page</h1>'
        . '<details><summary>Green<' . $tag . $style . '>75 degrees</' . $tag . '></summary><p>Words.</p></details>'
        . '<details><summary>Black<' . $tag . $style . '>95 degrees</' . $tag . '></summary><p>Words.</p></details>'
        . '<p>Closing words so the page has some text.</p></main>';
    $result = ( new HtmlTransformer() )->transform($html)->toArray();
    $document = HtmlSerialization::parseDocument($result['serialized_blocks']);
    $part = ( new DOMXPath($document) )->query('//summary//*[not(*) and text()="75 degrees"]')->item(0);
    if ( ! $part instanceof DOMElement ) {
        $failures[] = $name . ': missing summary part';
        continue;
    }

    $inline = SourceDeclarations::inline($part);
    $fixedSize = 1 === count($sizes) ? $sizes[''] : null;
    if ( ($editorStyle['font-size'] ?? $fixedSize) !== ($inline['font-size'] ?? null) ) {
        $failures[] = $name . ': wrong inline font size';
    }
    // A kept format tag can supply inherited size from outside its nested mark.
    $owner = 'mark' === $part->tagName && $tag === $part->parentNode->nodeName ? $part->parentNode : $part;
    $css = implode("\n", array_map(static fn (array $asset): string => 'css' === $asset['kind'] ? $asset['content'] : '', $result['assets']));
    $declarations = $matchingDeclarations(new CssRuleTree($css), $owner);
    if ( null === $fixedSize ) {
        foreach ( $sizes as $width => $size ) {
            if ( $size !== ($declarations[$width]['font-size'] ?? null) ) {
                $failures[] = $name . ': part misses ' . $size . ' at ' . ( '' === $width ? 'base' : $width . 'px' );
            }
        }
    }
    foreach ( $paint as $width => $properties ) {
        foreach ( $properties as $property => $value ) {
            if ( $value !== ($declarations[$width][$property] ?? null) || ($inline[$property] ?? null) !== ($editorStyle[$property] ?? null) ) {
                $failures[] = $name . ': author rule for ' . $property . ' does not reach the part or is frozen inline';
            }
        }
    }
    if ( null !== $neutral ) {
        $base = $inline + ($declarations[''] ?? array());
        if ( 'mark' !== $part->tagName
            || ($base['color'] ?? null) !== ($editorStyle['color'] ?? ($neutral ? 'inherit' : null))
            || ($base['background-color'] ?? null) !== ($neutral ? 'transparent' : null) ) {
            $failures[] = $name . ': wrong resting mark paint';
        }
    }
}

if ( array() !== $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}

echo 'Summary part responsive size: ' . count($cases) . " cases passed\n";
