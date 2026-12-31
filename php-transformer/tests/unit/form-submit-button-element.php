<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Which button style the theme gets when a site has fewer than three buttons,
// counting the submits of the forms a provider renders.
$css = '.a,.b{background:#763c1d;color:#fff;border:0;border-radius:24px}.a{padding:7px;font-size:12px}.b{padding:11px;font-size:20px}'
    . '.dark{display:inline-block;padding:9px 18px;background:#0b142c;color:#fff;border:0;border-radius:24px}.square{background:#763c1d;color:#fff;border:0;border-radius:0}'
    . '.lined{background:#763c1d;color:#fff;border:2px solid #111;border-radius:24px}.text{background:none;color:#763c1d;border:0;padding:0}'
    // A capture keeps one stylesheet per device: the desktop copy repeats the phone's.
    . '.twice{background:#763c1d;color:#fff;border:0;border-radius:24px}@media(min-width:767px){.twice{background:#763c1d;color:#fff;border:0;border-radius:24px}}'
    . '.turns{background:#763c1d;color:#fff;border:0;border-radius:24px}@media(min-width:767px){.turns{background:#0b142c}}';
$form = static fn(string $class): string => '<form method="post"><label for="n">Name</label><input id="n" name="name"><label for="m">Message</label><textarea id="m" name="message"></textarea><input type="date" name="day"><button class="' . $class . '">Send</button></form>';
$button = static function (string ...$bodies) use ($css): array {
    $files = array();
    foreach ($bodies as $index => $body) $files[0 === $index ? 'index.html' : "page-$index.html"] = "<!doctype html><html><head><title>Page $index</title><style>$css</style></head><body><main><h1>Page $index</h1><p>Copy.</p>$body</main></body></html>";
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    $theme = json_decode(array_column($plan['writes'], 'payload', 'target_path')['theme.json']['data'], true, 512, JSON_THROW_ON_ERROR);
    $style = $theme['styles']['elements']['button'] ?? array();
    $palette = array_column($theme['settings']['color']['palette'] ?? array(), 'color', 'slug');
    $color = static fn(?string $value): ?string => null === $value ? null : ($palette[str_replace('var:preset|color|', '', $value)] ?? $value);
    return array(
        'fill' => $color($style['color']['background'] ?? null),
        'text' => $color($style['color']['text'] ?? null),
        'radius' => $style['border']['radius'] ?? null,
        'border' => isset($style['border']['width']) ? $style['border']['width'] . ' ' . $style['border']['style'] . ' ' . $color($style['border']['color']) : null,
        'padding' => isset($style['spacing']['padding']),
    );
};
$brown = array('fill' => '#763c1d', 'text' => '#ffffff', 'radius' => '24px', 'border' => null, 'padding' => false);
// No shared look: only what every button renders may be stated, as before.
$none = array('radius' => null, 'border' => null, 'padding' => false);
$failures = array();
foreach (array(
    'two submits that share a look, padding and size aside' => array($brown, $form('a'), $form('b')),
    'two submits of a different fill' => array($none + array('fill' => null), $form('a'), $form('dark')),
    'two submits of a different corner' => array($none, $form('a'), $form('square')),
    'two submits of a different border' => array($none, $form('a'), $form('lined')),
    'one lone submit' => array(array('padding' => true) + $brown, $form('a')),
    'one lone submit with a border' => array(array('border' => '2px solid #111111') + $brown, $form('lined')),
    'a submit beside one that is plain text' => array(array('padding' => true) + $brown, $form('a'), $form('text')),
    'a lone submit that is plain text' => array($none, $form('text')),
    'a submit whose desktop rule repeats its phone rule' => array($brown, $form('twice')),
    'a submit whose desktop rule changes its fill' => array($none + array('fill' => null), $form('turns')),
) as $case => $row) {
    $expected = array_shift($row);
    $actual = $button(...$row);
    if (array() !== array_diff_assoc(array_map('json_encode', $expected), array_map('json_encode', $actual))) $failures[] = $case . ': expected ' . json_encode($expected) . ', got ' . json_encode($actual);
}
// Three buttons of the site's own decide without the submits.
$links = str_repeat('<p>Copy.</p><a class="dark" href="/page-1.html">More</a>', 3);
if ('#0b142c' !== $button($links . $form('a') . $form('a') . $form('a') . $form('a'))['fill']) $failures[] = 'submits outvote three buttons of the site';
if (array() !== $failures) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "Form submit button element passed\n";
