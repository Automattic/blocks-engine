<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};

// A phone menu whose media rule resets the list's padding, which a more
// specific rule outside the media query can still win back.
$page = static function (string $css, string $direction = 'ltr', int $current = 0, string $list = ''): string {
    $items = '';
    foreach (array('Home', 'About', 'Contact') as $index => $label) {
        $items .= '<li' . ($index === $current ? ' class="active"' : '') . '><a href="/' . strtolower($label) . '/"' . ($index === $current ? ' aria-current="page"' : '') . '>' . $label . '</a></li>';
    }
    return '<!doctype html><html dir="' . $direction . '"><head><style>.burger{display:none}.items{display:flex;list-style:none;margin:0;padding:0}.items a{display:block;padding:10px}'
        . '@media (max-width:991px){.burger{display:block}.items{display:block;padding:0;margin:0}.panel{position:fixed;inset:80px 0 0;visibility:hidden}.panel.is-open{visibility:visible}}' . $css . '</style></head><body><header><a href="/">Brand</a>'
        . '<button class="burger" aria-controls="menu" aria-expanded="false" aria-label="Menu"><i></i></button><nav class="panel" id="menu"><ul class="items"' . $list . '>' . $items . '</ul></nav></header><main><p>Body.</p></main></body></html>';
};
$compile = static function (array $pages): array {
    $files = array();
    foreach ($pages as $path => $html) $files[] = array('path' => $path, 'content' => $html);
    return (new ArtifactCompiler())->compile(array('entrypoint' => array_key_first($pages), 'files' => $files))->toArray();
};
$padding = static function (array $result): string {
    $css = '';
    foreach ($result['assets'] ?? array() as $asset) if ('css' === ($asset['kind'] ?? '')) $css .= (string) ($asset['content'] ?? '');
    $pattern = '/\.is-menu-open:not\(\.disable-default-overlay\) \.wp-block-navigation__container\{(padding[^}]*)\}/';
    return 1 === preg_match($pattern, $css, $match) ? str_replace('!important', '', $match[1]) : '';
};

$ltr = 'html[dir="ltr"] .panel ul{padding-left:20px}';
$rtl = 'html[dir="rtl"] .panel ul{padding-right:20px}';
$gutter = '@media (max-width:991px){.panel{padding:25px}}';
$cases = array(
    'direction rule' => array($ltr, 'ltr', 'padding:0 0 0 20px'),
    'right-to-left rule' => array($rtl, 'rtl', 'padding:0 20px 0 0'),
    'inside a padded panel' => array($gutter . $ltr, 'ltr', 'padding:25px 25px 25px 45px'),
    'inside a padded panel, right to left' => array($gutter . $rtl, 'rtl', 'padding:25px 45px 25px 25px'),
    'mixed units' => array($gutter . 'html[dir="ltr"] .panel ul{padding-left:2em}', 'ltr', 'padding:25px 25px 25px calc(25px + 2em)'),
    'custom property' => array(':root{--inset:20px}html[dir="ltr"] .panel ul{padding-left:var(--inset)}', 'ltr', 'padding:0 0 0 20px'),
    'logical side' => array('.panel .items{padding-inline-start:20px}', 'ltr', 'padding:0 0 0 20px'),
    'variable logical sides' => array('.items{--edges:20px 5px}.panel .items{padding-inline:var(--edges)}', 'ltr', 'padding:0 5px 0 20px'),
    'logical side, right to left' => array('.panel .items{padding-inline-start:20px}', 'rtl', ''),
    'shorthand' => array('.panel .items{padding:1px 2px 3px}', 'ltr', 'padding:1px 2px 3px 2px'),
    'reset wins' => array('.items{padding-left:20px}@media (max-width:991px){.panel .items{padding:0}}', 'ltr', ''),
    'wide screens only' => array('@media (min-width:992px){.panel .items{padding-left:20px}}', 'ltr', ''),
    'value it cannot restate' => array($gutter . '.panel .items{padding-left:inherit}', 'ltr', 'padding:25px'),
);
foreach ($cases as $name => [$css, $direction, $expected]) {
    $actual = $padding($compile(array('index.html' => $page($css, $direction))));
    $assert($expected === $actual, "{$name}: expected '{$expected}', got '{$actual}'.");
}
$assert('padding:0 0 0 7px' === $padding($compile(array('index.html' => $page($ltr, 'ltr', 0, ' style="padding-left:7px"')))), 'An inline padding wins over the stylesheet.');

// Where the direction rule does not match, the menu and its generated marker
// are those of a page without the rule.
$navigation = static fn (array $result): string => 1 === preg_match('/<!-- wp:navigation \{.*?\} -->/s', (string) $result['serialized_blocks'], $match) ? $match[0] : '';
foreach (array('', $gutter) as $panel) {
    $without = $compile(array('index.html' => $page($panel, 'rtl')));
    $with = $compile(array('index.html' => $page($panel . $ltr, 'rtl')));
    $assert('' !== $navigation($without) && $navigation($without) === $navigation($with) && $padding($without) === $padding($with), 'A direction rule that does not match changes nothing.');
}

// Pages that differ only in their current item share one header.
$plan = $compile(array('index.html' => $page($ltr), 'about/index.html' => $page($ltr, 'ltr', 1), 'contact/index.html' => $page($ltr, 'ltr', 2)))['source_reports']['wordpress_site_plan'];
$assert(1 === count(array_filter($plan['template_parts'], static fn (array $part): bool => 'header' === $part['area'])), 'Every page shares the header.');

echo "navigation overlay list padding contract passed\n";
