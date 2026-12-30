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

// The paragraph names the text styles it renders in block support, so the
// editor's controls reach them: the label's where it states them, else the box's.
$attributes = static function (string $css, string $inner): array {
    $source = '<!doctype html><html><head><style>*{box-sizing:border-box}body{color:#222}' . $css . '</style></head><body><main><h1>Steps</h1><div class="steps"><div class="step">' . $inner . '<p>Apply online.</p></div></div></main></body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $source)))->toArray()['source_reports']['wordpress_site_plan'];
    if (1 !== preg_match('/<!-- wp:paragraph (\{[^\n]*?\}) -->\s*<p [^>]*>1<\/p>/', (string) $plan['pages'][0]['canonical_block_markup'], $match)) return array('', array());
    $attrs = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
    $color = (string) ($attrs['style']['color']['text'] ?? '');
    $slug = $attrs['textColor'] ?? (str_starts_with($color, 'var:preset|color|') ? substr($color, 17) : '');
    foreach ($plan['theme']['design_system']['palette'] ?? array() as $entry) if ($slug === $entry['slug']) $color = strtolower((string) $entry['color']);
    return array($color, $attrs);
};
foreach (array(
    'a label coloured by its class' => array($count, '<div class="count">1</div>', array('#fff', '#ffffff')),
    'a label coloured by a custom property' => array(':root{--ink:#fff}.count{color:var(--ink)}', '<div class="count">1</div>', array('#fff', '#ffffff')),
    'a label coloured by its place in the box' => array('.badge div{color:#fff}', '<div>1</div>', array('#fff', '#ffffff')),
    'a label coloured inline' => array('', '<div style="color:#fff">1</div>', array('#fff', '#ffffff')),
    'a label in the colour of its box' => array('.count{font-weight:500}', '<div class="count">1</div>', array('red', '#ff0000')),
) as $name => [$styles, $label, $expected]) {
    [$color, $attrs] = $attributes($badge . $styles, '<div class="badge">' . $label . '</div>');
    $check($name . ' names the colour it renders, got ' . json_encode($attrs), in_array($color, $expected, true));
}
[, $attrs] = $attributes($badge . '.badge{font-family:Georgia,serif}', '<div class="badge"><div style="font-family:Arial,sans-serif">1</div></div>');
$check('a label names its own family, not its box\'s, got ' . json_encode($attrs), 'georgia' !== ($attrs['fontFamily'] ?? 'georgia') || str_contains((string) ($attrs['style']['typography']['fontFamily'] ?? ''), 'Arial'));

if (array() !== $failures) {
    throw new RuntimeException("Painted text frame fold:\n- " . implode("\n- ", $failures));
}
echo "Painted text frame fold passed.\n";
