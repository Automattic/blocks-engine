<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A card link lowered to a stretched link puts a generated `<a>` inside the
// card's title. An author rule for links inside the card never matched the
// source link, which stood around the card, so it must not paint the
// generated one. Real links keep the rule.
const GUARD = ':not(:where(.blocks-engine-stretched-link-carrier:not(.wp-block-image)>a))';

/** @return array{markup: string, css: string, support: string} */
$transform = static function (string $css, string $cards): array {
    $html = '<style>' . $css . '</style><main class="page"><section>' . $cards
        . '<div class="panel"><p>Text with <a href="/other">a real link</a>.</p></div></section></main>';
    $out = (new HtmlTransformer())->transform($html)->toArray();
    $author = '';
    $support = '';
    foreach ($out['assets'] as $asset) {
        if (str_contains((string) ($asset['path'] ?? ''), 'engine-support')) {
            $support .= (string) ($asset['content'] ?? '');
        } else {
            $author .= (string) ($asset['content'] ?? '');
        }
    }
    return array('markup' => (string) $out['serialized_blocks'], 'css' => $author, 'support' => $support);
};
$check = static function (bool $condition, string $message, array $out): void {
    if (!$condition) {
        throw new RuntimeException($message . "\n" . $out['markup'] . "\n" . $out['css'] . "\n" . $out['support']);
    }
};
/** Each rule whose body holds `$body`: its selector list. */
$preludes = static function (string $css, string $body): string {
    preg_match_all('/([^{}]*)\{[^{}]*' . preg_quote($body, '/') . '[^{}]*\}/', $css, $matches);
    return implode("\n", $matches[1]);
};

$card = '<a class="entry" href="/one"><div class="panel"><div class="art"></div>%s</div></a>';
$heading = sprintf($card, '<h3>First title</h3><p>Summary</p>');
$paragraph = '<a class="entry" href="/one"><div class="art"></div><p class="panel">Only text</p></a>';
$base = '.art{height:40px;background:#ccc}.entry{color:inherit;text-decoration:none}.page .panel{color:rgb(33,33,33)}';

foreach (array('h3' => $heading, 'p' => $paragraph) as $tag => $source) {
    foreach (array(
        '.page section .panel a' => 'descendant',
        '.page section .panel a:hover' => 'state',
        '.page section .panel:hover a' => 'ancestor state',
        '.panel a' => 'same weight as the link colour control',
        '.page a[href]' => 'attribute',
    ) as $selector => $name) {
        $out = $transform($base . $selector . '{color:rgb(26,72,147)}', $source);
        $check(1 === preg_match('/<' . $tag . '\b[^>]*blocks-engine-stretched-link-carrier[^>]*><a href="\/one">/', $out['markup']), "$tag $name: the card link must be stretched from its text", $out);
        $check(str_contains($preludes($out['css'], 'rgb(26,72,147)'), GUARD), "$tag $name: a link rule inside the card must not paint the generated link", $out);
    }
}

// A rule that matches the source card link itself paints the group it became,
// not the generated link too, also when the rule paints a social link as well.
$social = '<div class="social"><a class="icon" href="https://www.instagram.com/example" aria-label="Instagram"><svg width="24" height="24" viewBox="0 0 24 24"><path d="M0 0h24v24H0z"></path></svg></a><a class="icon" href="https://www.facebook.com/example" aria-label="Facebook"><svg width="24" height="24" viewBox="0 0 24 24"><path d="M0 0h24v24H0z"></path></svg></a></div>';
foreach (array('' => 'no social link', $social => 'social link') as $extra => $name) {
    $out = $transform($base . '.page section a{color:inherit;text-decoration:underline!important}', $heading . $extra);
    $check(('' === $extra) !== str_contains($out['markup'], 'wp:social-link '), "$name: the fixture must hold what it names", $out);
    $check(1 === preg_match('/section [^{]*' . preg_quote(GUARD, '/') . '/', $preludes($out['css'], 'underline!important')), "$name: a rule matching the card link must not paint the generated link", $out);
}

// Rules that cannot outweigh the inherited paint, rules that name another
// element, focus styles, and rules outside the card stay as authored.
foreach (array('a', 'a:hover', '.page .panel a.more', '.page .panel a:focus-visible', '.page .aside a', '.page .panel em') as $selector) {
    $out = $transform($base . $selector . '{color:rgb(26,72,147)}', $heading . '<div class="aside"><a href="/aside">Aside</a></div>');
    $check(!str_contains($out['css'], GUARD), "$selector: must stay as authored", $out);
}

// No generated link, no guard.
$out = $transform($base . '.page .panel a{color:rgb(26,72,147)}', '');
$check(!str_contains($out['css'], GUARD), 'A page without a stretched link keeps its link rules', $out);

// The title inherits its text's colour until the block sets its own link colour.
$out = $transform($base . '.page .panel a{color:rgb(26,72,147)}', $heading);
$check(str_contains($out['support'], ':where(.blocks-engine-stretched-link-carrier:not(.has-link-color))>a{color:inherit}'), 'The inherited colour must yield to the link colour control', $out);
$check(0 === preg_match('/\.blocks-engine-stretched-link-carrier>a\{[^}]*(?<![-\w])color:/', $out['support']), 'No unconditional colour may mask the link colour control', $out);
$check(!str_contains($out['support'], ':where(.blocks-engine-propagated-link-color)>a{color'), 'The propagated colour yields to the control as well', $out);

echo "Stretched link author link rules passed\n";
