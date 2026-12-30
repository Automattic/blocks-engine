<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A text column beside a tall cover in a two-column grid is stretched to the
// row's height, which makes its own block size definite (CSS Grid 11.1). Its
// `1fr` row then takes the leftover height and the details aligned to that
// row's end sit at the column's bottom. Collapsing the row to a content-sized
// track stacks them directly under the description instead.
$failures = array();
$css = static function (string $html): string {
    $result = (new HtmlTransformer())->transform($html)->toArray();
    return implode("\n", array_column($result['assets'] ?? array(), 'content'));
};
$body = '<div class="project"><div class="info"><p>A short description of the project.</p><div class="details">Project type</div></div><div class="cover"></div></div>';

$stretched = $css('<style>.project { display: grid; grid-template-columns: 1fr 1fr; }
.info { display: grid; grid-template-rows: min-content min-content 1fr; }
.details { grid-row: 3; align-self: end; }
.cover { height: 600px; }</style>' . $body);
if ( ! preg_match('/\.info\s*\{[^}]*grid-template-rows:\s*min-content min-content 1fr/', $stretched) ) {
    $failures[] = "A grid stretched beside a taller sibling must keep its fr row.\n" . $stretched;
}

$conditional = $css('<style>.project { display: grid; grid-template-columns: 1fr 1fr; }
.info { display: grid; }
@media (min-width: 1000px) { .info { grid-template-rows: min-content min-content 1fr; } .details { grid-row: 3; align-self: end; } }
.cover { height: 600px; }</style>' . $body);
if ( ! preg_match('/@media \(min-width:\s*1000px\)\s*\{\s*\.info\s*\{[^}]*grid-template-rows:\s*min-content min-content 1fr/', $conditional) ) {
    $failures[] = "A conditional fr row on a grid stretched beside a taller sibling must stay fractional.\n" . $conditional;
}

$alone = $css('<style>.project { display: grid; grid-template-columns: 1fr 1fr; }
.info { display: grid; grid-template-rows: min-content min-content 1fr; }
.details { grid-row: 3; align-self: end; }</style><div class="project"><div class="info"><p>A short description of the project.</p><div class="details">Project type</div></div></div>');
if ( ! preg_match('/\.info\s*\{[^}]*grid-template-rows:\s*min-content min-content minmax\(auto,\s*max-content\)/', $alone) ) {
    $failures[] = "A stretched grid with no in-flow sibling still collapses its fr row.\n" . $alone;
}

$started = $css('<style>.project { display: grid; grid-template-columns: 1fr 1fr; align-items: start; }
.info { display: grid; grid-template-rows: min-content min-content 1fr; }
.details { grid-row: 3; align-self: end; }
.cover { height: 600px; }</style>' . $body);
if ( ! preg_match('/\.info\s*\{[^}]*grid-template-rows:\s*min-content min-content minmax\(auto,\s*max-content\)/', $started) ) {
    $failures[] = "A grid item its parent does not stretch still collapses its fr row.\n" . $started;
}

if ( array() !== $failures ) {
    fwrite(STDERR, implode("\n\n", $failures) . "\n");
    exit(1);
}

echo "stretched-grid-item-fractional-row: ok\n";
