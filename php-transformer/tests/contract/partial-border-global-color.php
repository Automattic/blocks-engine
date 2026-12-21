<?php
declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;

// A later border-color states every side, but only the bottom side paints in
// the source. Core's :where(.has-border-color){border-style:solid} would turn
// a global border color into a solid medium (3px) border on all four sides, so
// the color must be carried by the painting side only, for any border block.
// The repeated group color may bind to the generated palette preset.
$html = <<<'HTML'
<html data-palette="folder"><style>
:root{--edge:#cdd8df}
.faq details{border-bottom:1px solid #ccd7c9}
html[data-palette=folder] .faq details{border-color:var(--edge)}
.faq summary{display:flex;justify-content:space-between;padding:22px 0;list-style:none}
.list .row{border-bottom:1px solid #ccd7c9;padding:8px}
html[data-palette=folder] .list .row{border-color:var(--edge)}
</style>
<div class="faq">
  <details><summary>Where can my advertisement appear?</summary><p>In local venues.</p></details>
  <details><summary>How much does it cost?</summary><p>It depends.</p></details>
</div>
<div class="list"><div class="row"><p>First row</p></div><div class="row"><p>Second row</p></div></div>
</html>
HTML;

$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
$markup = $result['source_reports']['wordpress_site_plan']['pages'][0]['canonical_block_markup'];

/**
 * Resolve each side's rendered border under Core's has-border-color rule and
 * the element's inline declarations (which always win over the :where rule).
 *
 * @return array<string, array{style: string, width: string, color: string}>
 */
$render = static function (string $class, string $style): array {
    $sides = array();
    foreach (array('top', 'right', 'bottom', 'left') as $side) {
        $sides[$side] = array(
            'style' => preg_match('/(?:^|\s)has-border-color(?:\s|$)/', $class) ? 'solid' : 'none',
            'width' => 'medium',
            'color' => 'currentcolor',
        );
    }
    foreach (SourceDeclarations::parse(html_entity_decode($style, ENT_QUOTES | ENT_HTML5)) as $property => $value) {
        if (1 === preg_match('/^border-(width|style|color)$/', $property, $m)) {
            foreach (array_keys($sides) as $side) {
                $sides[$side][$m[1]] = strtolower(trim($value));
            }
        } elseif (1 === preg_match('/^border-(top|right|bottom|left)-(width|style|color)$/', $property, $m)) {
            $sides[$m[1]][$m[2]] = strtolower(trim($value));
        } elseif (str_starts_with($property, 'border') && 'border-radius' !== $property) {
            throw new RuntimeException('Unexpected border declaration in the saved markup: ' . $property);
        }
    }
    return $sides;
};

$checked = 0;
foreach (array('wp-block-accordion-item' => array('Where can my advertisement appear?', 'How much does it cost?'), 'wp-block-group' => array('First row', 'Second row')) as $blockClass => $labels) {
    preg_match_all('/<div\b[^>]*\bclass="(' . $blockClass . '\b[^"]*)"[^>]*>/', $markup, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
    $rows = array();
    foreach ($matches as $match) {
        $tag = $match[0][0];
        $style = 1 === preg_match('/\bstyle="([^"]*)"/', $tag, $styleMatch) ? $styleMatch[1] : '';
        if (str_contains($style, 'border')) {
            $rows[] = array('tag' => $tag, 'class' => $match[1][0], 'style' => $style);
        }
    }
    if (count($labels) !== count($rows)) {
        throw new RuntimeException("Expected one bordered $blockClass per source row: " . $markup);
    }
    foreach ($rows as $row) {
        $sides = $render($row['class'], $row['style']);
        foreach (array('top', 'right', 'left') as $side) {
            if (!in_array($sides[$side]['style'], array('none', 'hidden'), true) && !preg_match('/^0(?:\.0+)?[a-z%]*$/', $sides[$side]['width'])) {
                throw new RuntimeException("The $side side of $blockClass must not paint: " . $row['tag']);
            }
        }
        $bottom = $sides['bottom'];
        if ('solid' !== $bottom['style'] || '1px' !== $bottom['width'] || ('#cdd8df' !== $bottom['color'] && !preg_match('/^var\(--wp--preset--color--[a-z0-9-]+\)$/', $bottom['color']))) {
            throw new RuntimeException("The $blockClass keeps its 1px #cdd8df bottom border: " . $row['tag']);
        }
        ++$checked;
    }
}

echo "PASS: A global border color over a one-sided border paints only that side ($checked blocks).\n";
