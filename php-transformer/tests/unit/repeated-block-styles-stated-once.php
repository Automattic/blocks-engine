<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RepeatedBlockStyles;

$check = static function (bool $condition, string $message, mixed $actual = null): void {
    if (!$condition) throw new RuntimeException($message . (null === $actual ? '' : ': ' . json_encode($actual, JSON_UNESCAPED_SLASHES)));
};

// Twelve list items share a style, except one with its own padding, and three
// cards repeat theirs. Each look is stated once in theme.json, and the page
// renders as the source does.
$card = static fn(string $title, array $items, string $last = ''): string => '<article class="offer"><h2>' . $title . '</h2><ul class="ticks">' . implode('', array_map(static fn(string $item): string => '<li>' . $item . '</li>', $items)) . $last . '</ul></article>';
$html = '<main><h1>Workshops</h1><section class="offers">'
    . $card('Bread', array('Flour', 'Water', 'Salt', 'Time')) . $card('Pasta', array('Eggs', 'Semolina', 'Oil', 'Rolling'))
    . $card('Pickles', array('Jars', 'Vinegar', 'Dill'), '<li class="last">Patience</li>')
    . '</section></main>';
$css = '*{box-sizing:border-box}body{margin:0;font:16px/1.5 Arial,sans-serif;color:#222}main{padding:24px}.offers{display:grid;gap:20px}.offer{background:#fafafa;border-radius:12px;padding:18px}.ticks{list-style:none;margin:0;padding:0}.ticks li{margin:9px 0;padding:3px 0 3px 26px}.ticks li.last{padding-left:40px}';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<!doctype html><html lang="en"><head><title>Workshops</title><link rel="stylesheet" href="style.css"></head><body>' . $html . '</body></html>',
    'style.css' => $css,
)))->sourceReports['wordpress_site_plan'];
$writes = array_column($plan['writes'], 'payload', 'target_path');
$theme = json_decode($writes['theme.json']['data'], true);
$body = trim((string) preg_replace('/<!--.*?-->/s', '', $plan['pages'][0]['canonical_block_markup']));

// Global Styles as WordPress prints the parts this page uses.
$globalStyles = static function (array $theme): string {
    $css = '';
    foreach (array('spacing' => $theme['settings']['spacing']['spacingSizes'] ?? array(), 'color' => $theme['settings']['color']['palette'] ?? array(), 'font-size' => $theme['settings']['typography']['fontSizes'] ?? array()) as $kind => $presets) {
        foreach ($presets as $preset) $css .= '--wp--preset--' . $kind . '--' . $preset['slug'] . ':' . ($preset['size'] ?? $preset['color']) . ';';
    }
    $css = ':root{' . $css . '}:root :where(.is-layout-flow)>*{margin-block-start:0;margin-block-end:0}';
    $selectors = array('core/list-item' => '.wp-block-list > li', 'core/group' => '.wp-block-group');
    foreach ($theme['styles']['blocks'] ?? array() as $name => $styles) {
        $selector = $selectors[$name] ?? throw new RuntimeException('Unexpected block style on ' . $name);
        preg_match_all('/&([^{&]+)\{([^}]*)\}/', $styles['css'] ?? '', $rules, PREG_SET_ORDER);
        foreach ($rules as [, $suffix, $rule]) $css .= ":root :where($selector$suffix){" . $rule . '}';
    }
    return $css;
};

// The style bytes the page delivers, against each block stating its own.
preg_match_all('/<(li|article)\b[^>]*?\sclass="([^"]*)"[^>]*>/', $body, $tags, PREG_SET_ORDER);
$delivered = strlen(json_encode($theme['styles']['blocks'] ?? array(), JSON_UNESCAPED_SLASHES));
foreach ($tags as [$tag]) $delivered += preg_match('/\sstyle="[^"]*"/', $tag, $style) ? strlen($style[0]) : (preg_match('/ is-style-[\w-]+/', $tag, $style) ? strlen($style[0]) : 0);
$check($delivered < 1700, 'Repeated styles must be stated once, not on each block', $delivered);
$check(1 === preg_match('/<li class="last[^"]*" style="[^"]*padding-left:/', $body), 'A block with its own value must keep it');
$check(1 === preg_match('/register_block_style\( \$block, array\( \'name\' => \$slug/', $writes['functions.php']['data']), 'Named styles must be registered');

$chrome = HeadlessChrome::find();
if ('' !== $chrome) {
    $sheets = implode('', array_map(static fn(array $asset): string => 'css' === ($asset['kind'] ?? null) && 'editor' !== ($asset['stylesheet_target'] ?? 'both') ? (string) ($asset['content'] ?? '') : '', $plan['assets']));
    $measure = static function (string $styles, string $body) use ($chrome): array {
        $file = tempnam(sys_get_temp_dir(), 'repeated-styles-') . '.html';
        $script = "<script>const read=(selector,keys)=>[...document.querySelectorAll(selector)].map(e=>{const s=getComputedStyle(e);return keys.map(k=>s[k]).join(' ')});"
            . "const box=['paddingTop','paddingRight','paddingBottom','paddingLeft','marginTop','marginBottom','borderTopLeftRadius'];"
            . "document.body.innerHTML='<pre id=\"out\">'+JSON.stringify({items:read('main ul li',box),cards:read('article',box)})+'</pre>';</script>";
        file_put_contents($file, '<!doctype html><html><head><meta charset="utf-8"><style>' . $styles . '</style></head><body>' . $body . $script . '</body></html>');
        try {
            $dom = HeadlessChrome::domWhenPresent($chrome, 'file://' . $file, '#out');
        } finally {
            unlink($file);
        }
        if (!preg_match('/<pre id="out">(.*?)<\/pre>/s', $dom, $match)) throw new RuntimeException('Chrome measured nothing');
        return json_decode(html_entity_decode($match[1]), true, 512, JSON_THROW_ON_ERROR);
    };
    $source = $measure($css, $html);
    $check(12 === count($source['items']) && 3 === count($source['cards']), 'The source page must render every block', $source);
    $rendered = $measure($sheets . $globalStyles($theme), $body);
    $check($source === $rendered, 'Every block must render as in the source', array($source, $rendered));

    // One edit reaches every block that names the style, and no other.
    $edited = $theme;
    $edited['styles']['blocks']['core/list-item']['css'] = preg_replace('/padding-left:[^;}]+/', 'padding-left:50px', $theme['styles']['blocks']['core/list-item']['css']);
    $lefts = array_map(static fn(string $row): string => explode(' ', $row)[3], $measure($sheets . $globalStyles($edited), $body)['items']);
    $check(array_merge(array_fill(0, 11, '50px'), array('40px')) === $lefts, 'Editing the shared style must change its blocks only', $lefts);
}

// What moves, by the sheets delivered and the views that would print the rule.
$note = static fn(string $class = ''): string => '<!-- wp:paragraph {' . ('' === $class ? '' : '"className":"' . $class . '",') . '"style":{"typography":{"fontWeight":"600","letterSpacing":"3px","textTransform":"uppercase"}}} --><p' . ('' === $class ? '' : ' class="' . $class . '"') . ' style="font-weight:600;letter-spacing:3px;text-transform:uppercase">Note</p><!-- /wp:paragraph -->';
$plain = '<!-- wp:paragraph --><p>Plain</p><!-- /wp:paragraph -->';
$quiet = str_repeat($note(), 5) . $note('quiet');
$relying = '<!-- wp:paragraph {"className":"quiet"} --><p class="quiet">Plain</p><!-- /wp:paragraph -->';
foreach (array(
    'identical styles move' => array(array(str_repeat($note(), 6)), '', 6, ''),
    'a rule every element overrides inline leaves its sheet' => array(array($quiet), '.quiet{letter-spacing:0;color:red}', 6, '.quiet{color:red}'),
    'a rule another element relies on keeps its block inline' => array(array($quiet . $relying), '.quiet{letter-spacing:0}', 5, '.quiet{letter-spacing:0}'),
    'whatever route the rule is for' => array(array($quiet . $relying), '.quiet:where(:root.wide *){letter-spacing:0}', 5, '.quiet:where(:root.wide *){letter-spacing:0}'),
    'an important rule keeps its block inline' => array(array($quiet), '.quiet{letter-spacing:0!important}', 5, '.quiet{letter-spacing:0!important}'),
    'views without the style would print more than it saves' => array(array(str_repeat($note(), 6), ...array_fill(0, 9, $plain)), '', 0, ''),
) as $case => [$pages, $sheet, $expected, $kept]) {
    $documents = array_map(static fn(string $markup): array => array('markup' => $markup), $pages);
    $hoisted = RepeatedBlockStyles::hoist($documents, array(), array(array('kind' => 'css', 'content' => $sheet)));
    $moved = preg_match_all('/<p class="[^"]*is-style-paragraph"/', implode('', $hoisted['markup']));
    $check(array($expected, $kept) === array($moved, $hoisted['assets'][0]['content']), $case, $hoisted);
}

fwrite(STDOUT, "Repeated block styles are stated once.\n");
