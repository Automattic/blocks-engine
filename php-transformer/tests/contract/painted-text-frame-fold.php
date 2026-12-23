<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A painted box around one bare label is the label's paragraph: the box keeps
// its element and rules, and the label's text styles are restated on it.
$compile = static function (string $css, string $inner = '<div class="badge"><div class="count">1</div></div>'): array {
    $source = '<!doctype html><html><head><style>*{box-sizing:border-box}' . $css . '</style></head><body><main><h1>Steps</h1><div class="steps"><div class="step">' . $inner . '<p>Apply online.</p></div></div></main></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $source)))->toArray();

    return array(
        (string) $result['serialized_blocks'],
        implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content')),
    );
};
$failures = array();
$check = static function (string $name, bool $ok) use (&$failures): void {
    if (! $ok) $failures[] = $name;
};
$isParagraph = static fn (string $markup): bool => 1 === preg_match('/<p class="[^"]*\bbadge\b[^"]*"[^>]*>1<\/p>/', $markup) && ! preg_match('/<div class="[^"]*\bbadge\b/', $markup);

$badge = '.badge{color:red;background-color:#0152db;border:8px solid #0152db;border-radius:100%;width:56px;height:56px;display:flex;justify-content:center;align-items:center}';
$count = '.count{color:#fff;font-size:1.6rem;font-weight:500}';

[$markup, $css] = $compile($badge . $count);
$check('a painted badge becomes its label\'s paragraph', $isParagraph($markup));
$check('the label\'s text styles outrank the box\'s own', 1 === preg_match('/<p class="[^"]*\b(be-inline-geometry-[a-f0-9]+)/', $markup, $carrier)
    && 1 === preg_match('/\.' . $carrier[1] . ':not\(#' . $carrier[1] . '\)\{([^}]*)\}/', $css, $rule)
    && str_contains($rule[1], 'color:#fff') && str_contains($rule[1], 'font-size:1.6rem') && str_contains($rule[1], 'font-weight:500')
    && ! str_contains($rule[1], '!important') && ! str_contains($markup, 'color:red'));
[$markup] = $compile('.badge{background-color:#0d0d0db0;padding:12px 14px;color:#fff;font-size:1.2rem}', '<div class="badge"><div>1</div></div>');
$check('an unstyled label folds without a carrier', $isParagraph($markup) && ! str_contains($markup, 'be-inline-geometry'));

$variable = str_replace('solid #0152db', 'solid var(--brand)', $badge) . $count;
[$markup] = $compile(':root{--brand:#0152db}' . $variable);
$check('a border colour from a custom property folds', $isParagraph($markup));

foreach (array(
    'a border whose custom property is the text colour' => ':root{--brand:currentColor}' . $variable,
    'a box sized by a font-relative custom property' => ':root{--size:3em}' . str_replace('width:56px', 'width:var(--size)', $badge) . $count,
    'a label with its own padding' => $badge . $count . '.count{padding:4px}',
    'a label painted itself' => $badge . $count . '.count{background:#000}',
    'a label restyled at one width' => $badge . $count . '@media(max-width:600px){.count{font-size:1rem}}',
    'a label restyled in a state of the box' => $badge . $count . '.badge:hover .count{color:#000}',
    'a label sized from the box' => $badge . '.count{font-size:1.5em}',
    'a box measured in its own font size' => str_replace('56px', '3em', $badge) . $count,
    'a border in the text colour' => '.badge{background-color:#eee;border:1px solid}' . $count,
    'a box with generated content' => $badge . $count . '.badge::before{content:"No. "}',
    'a box that clips its text' => $badge . $count . '.badge{overflow:hidden;text-overflow:ellipsis}',
) as $name => $styles) {
    [$markup] = $compile($styles);
    $check($name . ' keeps its group', ! $isParagraph($markup));
}
[$markup] = $compile($badge . $count, '<div class="badge"><div class="count">1<b>st</b></div></div>');
$check('a label with inline elements keeps its group', 1 === preg_match('/<div class="[^"]*\bbadge\b/', $markup));

if (array() !== $failures) {
    throw new RuntimeException("Painted text frame fold:\n- " . implode("\n- ", $failures));
}
echo "Painted text frame fold passed.\n";
