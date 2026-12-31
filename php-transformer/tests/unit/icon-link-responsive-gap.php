<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$transform = static function (string $html, string $css): array {
    $result = (new HtmlTransformer())->transform('<style>' . $css . '</style>' . $html)->toArray();
    return array($result['serialized_blocks'], implode("\n", array_column($result['assets'], 'content')));
};
$failures = 0;
$assert = static function (bool $ok, string $message) use (&$failures): void {
    if ( ! $ok ) {
        fwrite(STDERR, "FAIL: $message\n");
        ++$failures;
    }
};

$fixture = dirname(__DIR__, 3) . '/fixtures/generated-sites/chatgpt-06';
[$blocks, $css] = $transform((string) file_get_contents($fixture . '/index.html'), (string) file_get_contents($fixture . '/style.css'));
preg_match('/(blocks-engine-synthetic-header-anchor-[a-f0-9]+)[^>]*><a class="name"/', $blocks, $name);
preg_match('/(blocks-engine-navigation-link-trailing-icon-[a-f0-9]+)[^"\n]*"[^\n]*?"label":"Get in touch"/', $blocks, $contact);
$nameSelector = 'p.' . ($name[1] ?? 'missing') . '>a';
$contactSelector = '.wp-block-navigation-item.' . ($contact[1] ?? 'missing') . '>.wp-block-navigation-item__content';
$assert(1 === preg_match('~' . preg_quote($nameSelector, '~') . '\{[^}]*column-gap:10px~', $css), 'brand link keeps the desktop gap');
$assert(1 === preg_match('~@media\s*\(max-width:\s*740px\)\s*\{\s*' . preg_quote($nameSelector, '~') . '\{[^}]*column-gap:6px~', $css), 'brand link follows the phone gap');
$assert(str_contains($css, $contactSelector . '{column-gap:0!important}'), 'contact link counts its gap only once');
$assert(1 === preg_match('~' . preg_quote($contactSelector, '~') . '::after\{[^}]*margin-inline-start:10px~', $css), 'contact icon keeps the desktop gap');
$assert(1 === preg_match('~@media\s*\(max-width:\s*740px\)\s*\{\s*' . preg_quote($contactSelector, '~') . '::after\{[^}]*margin-inline-start:6px~', $css), 'contact icon follows the phone gap');

$icon = '<svg class="icon" viewBox="0 0 15 24" width="15" height="24"><path d="M10 6L4 12l6 6"></path></svg>';
$link = '<nav aria-label="Shop"><a class="link" href="/shop">' . $icon . '<span>Back</span></a></nav>';
$base = '.link{display:flex;align-items:center;gap:9px}';
[$fixedBlocks, $fixedCss] = $transform($link, $base);
preg_match('/(blocks-engine-navigation-link-leading-icon-[a-f0-9]+)/', $fixedBlocks, $fixed);
[$sameBlocks, $sameCss] = $transform($link, $base . '@media(max-width:700px){.link{column-gap:9px}}');
$assert($fixedBlocks === $sameBlocks && isset($fixed[1]), 'an unchanged gap keeps the same block markup');
$iconRule = '~[^{}]*' . ($fixed[1] ?? 'missing') . '[^{}]*::before\{[^{}]*\}~';
preg_match_all($iconRule, $fixedCss, $fixedRules);
preg_match_all($iconRule, $sameCss, $sameRules);
$assert($fixedRules === $sameRules && str_contains(implode('', $fixedRules[0]), 'margin-inline-end:9px'), 'an unchanged gap keeps the same generated icon CSS');

[, $axes] = $transform($link, $base . '.icon{margin-right:2px}@media(max-width:700px){.link{column-gap:5px}.icon{margin:0}}@media(max-width:450px){.link{gap:3px 1px}.icon{margin-inline-end:4px}}');
$assert(str_contains($axes, 'margin-inline-end:calc(var(--be-icon-gap,9px) + var(--be-icon-margin,2px))'), 'desktop column gap and icon margin add together');
$assert(1 === preg_match('/@media\s*\(max-width:700px\)\{[^{}]+\{--be-icon-gap:5px\}/', $axes), 'column-gap overrides the desktop shorthand');
$assert(1 === preg_match('/@media\s*\(max-width:450px\)\{[^{}]+\{--be-icon-gap:1px\}/', $axes), 'the later shorthand restores the column axis');
$assert(1 === preg_match('/@media\s*\(max-width:700px\)\{[^{}]+\{--be-icon-margin:0px\}/', $axes), 'the icon margin can reset to zero');
$assert(1 === preg_match('/@media\s*\(max-width:450px\)\{[^{}]+\{--be-icon-margin:4px\}/', $axes), 'a logical icon margin adds to the active gap');

if ( $failures > 0 ) {
    exit(1);
}
echo "icon-link-responsive-gap: ok\n";
