<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// core/search cannot store the source input's class, so rules keyed on it are
// re-targeted onto .wp-block-search__input; a background-painted empty sibling
// becomes the search button, painted through ::before.
$css = '.finder .finder-input{background:transparent;color:#fff;max-width:105px}'
    . '.finder-input:focus{color:red}'
    . '@media(max-width:600px){.finder-input{max-width:80px}}'
    . '.finder-button-inner{display:block;width:16px;height:16px;background:url("/search.png") center/contain no-repeat}';
$rulesFor = static function (string $stylesheet, string $part): array {
    $rules = array();
    (new CssStylesheetTransformer())->visitStyleRules($stylesheet, static function (string $selector, string $body) use ($part, &$rules): void {
        if (str_contains($selector, $part)) $rules[] = $selector . '{' . $body . '}';
    });
    return $rules;
};
foreach (array(
    'input only' => array('', 'no-button'),
    'background icon' => array('<span class="finder-button"><span class="finder-button-inner"></span></span>', 'button-outside'),
) as $case => [$icon, $position]) {
    $html = '<table role="presentation"><tr><td class="finder"><span class="site-search"><form method="get"><input type="text" name="q" class="finder-input" placeholder="Search">' . $icon . '</form></span></td><td>Header</td></tr></table>';
    $result = (new HtmlTransformer())->transform($html, array('static_css' => $css))->toArray();
    $stylesheet = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
    $input = implode("\n", $rulesFor($stylesheet, 'wp-block-search__input'));
    $button = implode("\n", $rulesFor($stylesheet, 'wp-block-search__button'));
    $checks = array(
        'resting input rule' => 1 === preg_match('/wp-block-search__input[^{]*\{[^}]*color:#fff[^}]*max-width:105px/', $input),
        'state rule' => 1 === preg_match('/wp-block-search__input[^{]*:focus[^{]*\{[^}]*color:red/', $input),
        'media rule' => str_contains($input, 'max-width:80px'),
        'button position' => str_contains($result['serialized_blocks'], '"buttonPosition":"' . $position . '"'),
        'icon paint' => '' === $icon
            ? '' === $button
            : 1 === preg_match('/wp-block-search__button[^{]*::before\{[^}]*url\(/', $button) && str_contains($button, '>svg{display:none}'),
    );
    foreach ($checks as $name => $ok) if (!$ok) throw new RuntimeException("$case: $name\n$stylesheet");
}

// The input's pseudo-element rules follow it to core/search, states and weight included.
$page = '<!doctype html><html><head><style>.entry::placeholder{color:#123}.field .entry:focus::placeholder{color:#456}.entry::-webkit-input-placeholder{opacity:.5}.field input[type=search]::-webkit-search-decoration,.field input[type=search]::-webkit-search-cancel-button{display:none}</style></head><body>'
    . '<form role="search" action="/"><div class="field"><input class="entry" type="search" name="q" placeholder="Search"></div></form></body></html>';
$result = (new HtmlTransformer())->transform($page)->toArray();
$stylesheet = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
foreach (array('::placeholder' => 'color:#123', ':focus::placeholder' => 'color:#456', '::-webkit-input-placeholder' => 'opacity:.5', '::-webkit-search-cancel-button' => 'display:none') as $suffix => $paint) {
    if (1 !== preg_match('/wp-block-search__input\)(?::not\([^)]*\))*' . preg_quote($suffix, '/') . '\s*\{\s*' . preg_quote($paint, '/') . '/', $stylesheet)) {
        throw new RuntimeException("pseudo-element rule $suffix\n$stylesheet");
    }
}

// A rule that is wholly one `:where()` parses as its argument. Projecting its
// form-child edge onto core/search must measure spans on that same argument
// (it used to fatal on a missing span), and the authored compounds stay
// inside `:where()` so the projection adds no source specificity.
$page = '<!doctype html><html><head><style>:where(body .search-form > input){color:red}</style></head><body>'
    . '<form role="search" class="search-form" action="/"><input type="search" name="s" placeholder="Search"><button type="submit">Go</button></form>'
    . '</body></html>';
$result = (new HtmlTransformer())->transform($page)->toArray();
$stylesheet = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
if (1 !== substr_count($result['serialized_blocks'], '<!-- wp:search ')) throw new RuntimeException("where-wrapped host child: core/search\n" . $result['serialized_blocks']);
if (1 !== preg_match('/(?:^|[},\s])(:where\(body \.search-form\)\.wp-block-search\.blocks-engine-search-subject-[0-9a-f]+ :where\(\.wp-block-search__input\))[,{][^}]*\bcolor:red/', $stylesheet)) {
    throw new RuntimeException("where-wrapped host child: zero-specificity projection\n$stylesheet");
}
echo "Search source inner presentation passed.\n";
