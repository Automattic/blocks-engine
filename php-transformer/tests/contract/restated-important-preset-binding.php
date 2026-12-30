<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// A page builder writes each element's look inline and restates it for phones
// with `!important` class rules. Where the phone rule repeats the element's
// own colour, both name one token, so the block names the preset. Where the
// phone rule paints another colour, that rule hides the block's colour there
// and the block keeps its literal.
$html = '<!doctype html><html><head><link rel="stylesheet" href="site.css"></head><body><main>'
    . '<div class="panel p1" style="background-color:rgb(16, 32, 48);padding:20px">'
    . '<p class="t1" style="color:rgb(255, 255, 255);font-family:Lora, serif">Opening hours</p>'
    . '<p class="t2" style="color:rgb(255, 255, 255);font-family:Lora, serif">Visit the studio</p>'
    . '<p style="color:rgb(255, 255, 255);font-family:Lora, serif">Plain copy</p></div>'
    . '<div class="panel" style="background-color:rgb(255, 255, 255);padding:20px"><p style="color:rgb(16, 32, 48);font-family:Lato, sans-serif">Second panel copy</p>'
    . '<p style="color:rgb(16, 32, 48);font-family:Lato, sans-serif">More panel copy</p></div>'
    . '</main></body></html>';
$css = 'body{margin:0;background:#fff;color:#102030}'
    . '@media (max-width:600px){'
    . '.p1{background-color:rgb(16, 32, 48)!important}'
    . '.t1{color:rgb(255, 255, 255)!important;font-family:Lora, serif!important;line-height:20px!important}'
    . '.t2{color:rgb(255, 204, 0)!important;font-family:Lato, sans-serif!important}}';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html, 'site.css' => $css)))->toArray()['source_reports']['wordpress_site_plan'];

$palette = $families = array();
$styles = '';
foreach ($plan['writes'] as $write) {
    $data = (string) ($write['payload']['data'] ?? '');
    if ('theme.json' === $write['target_path']) {
        $settings = json_decode($data, true, 512, JSON_THROW_ON_ERROR)['settings'];
        $palette = array_column($settings['color']['palette'], 'slug', 'color');
        $families = array_column($settings['typography']['fontFamilies'], 'fontFamily', 'slug');
    }
    if (str_ends_with($write['target_path'], '.css')) $styles .= $data;
}
$markup = $plan['pages'][0]['canonical_block_markup'];
$block = static function (string $type, string $class) use ($markup, $assert): array {
    $assert(1 === preg_match('/<!-- wp:' . $type . ' (\{(?:(?!-->).)*"className":"[^"]*\b' . $class . '\b(?:(?!-->).)*\}) -->\s*(<[^>]+>)/', $markup, $match), 'The page keeps the ' . $class . ' ' . $type . ': ' . $markup);
    return array(json_decode($match[1], true, 512, JSON_THROW_ON_ERROR), $match[2]);
};
$white = $palette['#ffffff'] ?? null;
$navy = $palette['#102030'] ?? null;
$assert(null !== $white && null !== $navy, 'The palette names both colours: ' . json_encode($palette));

// The inline preset variable keeps the literal's cascade slot; an
// `!important` preset class would compete with the phone rule instead.
[$panel, $panelTag] = $block('group', 'p1');
$assert('var:preset|color|' . $navy === ($panel['style']['color']['background'] ?? null) && !isset($panel['backgroundColor']), 'A background its phone rule restates names the preset: ' . json_encode($panel));
$assert(str_contains($panelTag, 'background-color:var(--wp--preset--color--' . $navy . ')'), 'The saved panel reads the token inline: ' . $panelTag);
[$same, $sameTag] = $block('paragraph', 't1');
$assert('var:preset|color|' . $white === ($same['style']['color']['text'] ?? null) && !isset($same['textColor']), 'A text colour its phone rule restates names the preset: ' . json_encode($same));
$assert(str_contains($sameTag, 'color:var(--wp--preset--color--' . $white . ')'), 'The saved text reads the token inline: ' . $sameTag);
$assert(1 === preg_match('/^var:preset\|font-family\|([a-z0-9-]+)$/', (string) ($same['style']['typography']['fontFamily'] ?? ''), $family) && str_starts_with($families[$family[1]] ?? '', 'Lora'), 'A family its phone rule restates names its preset: ' . json_encode($same));
// The phone rules read the same tokens, so editing one reaches every width.
$styles = str_replace(', ', ',', $styles);
$assert(str_contains($styles, 'var(--wp--preset--color--' . $white . ',rgb(255,255,255))!important') && str_contains($styles, 'var(--wp--preset--color--' . $navy . ',rgb(16,32,48))!important'), 'The phone rules read the same tokens.');

// Another phone colour hides the block's own colour: not the token's alone.
[$other, $otherTag] = $block('paragraph', 't2');
$assert('rgb(255, 255, 255)' === ($other['style']['color']['text'] ?? null) && str_contains($otherTag, 'color:rgb(255, 255, 255)') && !isset($other['textColor']), 'A text colour its phone rule replaces stays a literal: ' . json_encode($other));
// Each family rule follows its own token: Lora at rest, Lato on phones.
$assert(1 === preg_match('/^var:preset\|font-family\|([a-z0-9-]+)$/', (string) ($other['style']['typography']['fontFamily'] ?? ''), $family) && str_starts_with($families[$family[1]] ?? '', 'Lora'), 'The resting family names its own preset: ' . json_encode($other));
$assert(1 === $plan['theme']['design_system']['metrics']['refusal_reasons']['important'], 'Only the replaced colour is refused: ' . json_encode($plan['theme']['design_system']['metrics']['refusal_reasons']));

echo "ok\n";
