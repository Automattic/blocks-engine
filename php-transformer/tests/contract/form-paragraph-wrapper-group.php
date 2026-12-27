<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A `<p>` around form fields holds blocks once the fields are converted, which
// a saved `<p>` cannot: the browser closes it at the first one. It imports as
// a core Group that keeps the paragraph's author rules and default margins.
// Contract scripts are discovered automatically by tests/run.php.
$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$compile = static function (string $css, string $form): array {
    $html = '<html><head><style>' . $css . '</style></head><body><main>' . $form . '</main></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
    $readable = array();
    $find = static function (array $value) use (&$find, &$readable): void {
        if ('html_form_fallback' === ($value['diagnostic_code'] ?? null)) $readable = $value['readable_blocks'] ?? array();
        foreach ($value as $child) if (is_array($child)) $find($child);
    };
    $find($result);
    $blocks = array();
    $walk = static function (array $tree, ?int $parent = null) use (&$walk, &$blocks): void {
        foreach ($tree as $block) {
            $key = count($blocks);
            $blocks[] = $block + array('parent' => $parent);
            $walk($block['innerBlocks'] ?? array(), $key);
        }
    };
    $walk($readable);
    $entity = null;
    foreach ($result['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array() as $declaration) {
        if ('forms' === ($declaration['type'] ?? null)) $entity = $declaration['payload']['entities'][0] ?? null;
    }
    $sheets = array();
    foreach ($result['source_reports']['wordpress_site_plan']['assets'] ?? array() as $asset) {
        if (is_string($asset['content'] ?? null) && str_contains($asset['content'], '{')) $sheets[] = $asset['content'];
    }
    return array('blocks' => $blocks, 'entity' => $entity, 'css' => implode("\n", $sheets));
};
$isShell = static fn (array $block): bool => str_ends_with((string) ($block['blockName'] ?? ''), '/layout-shell');
$frames = static fn (array $blocks): array => array_values(array_filter($blocks, static fn (array $block): bool => str_contains((string) ($block['attrs']['className'] ?? ''), 'blocks-engine-form-paragraph-frame')));
$assertNoParagraphHoldsBlocks = static function (array $blocks, string $case) use ($assert): void {
    foreach ($blocks as $block) {
        $assert(!in_array('p', array_column($block['attrs']['wrappers'] ?? array(), 'tagName'), true), $case . ': no wrapper is saved as a paragraph.');
        if (array() !== ($block['innerBlocks'] ?? array())) {
            $assert(0 === preg_match('/<p\b/i', implode('', array_filter($block['innerContent'] ?? array(), 'is_string'))), $case . ': no paragraph encloses blocks.');
        }
    }
};
$fields = '<p><label>Your name<br><span class="wrap"><input type="text" name="your-name" required></span></label></p>'
    . '<p><label>Your message<br><span class="wrap"><textarea name="msg"></textarea></span></label></p>'
    . '<p><input type="submit" value="Send"></p>';
$contact = '<form action="/contact" method="post">' . $fields . '</form>';

// A form a provider takes over: paragraphs are Groups, control boxes stay its shells.
$slot = $compile('p{margin:0 0 10px}form p{padding:3px}p:last-child{margin-bottom:0}', $contact);
$assertNoParagraphHoldsBlocks($slot['blocks'], 'provider form');
$paragraphs = $frames($slot['blocks']);
$assert(3 === count($paragraphs), 'Each paragraph around a field or button is a box of its own.');
foreach ($paragraphs as $group) {
    $assert('core/group' === $group['blockName'], 'A paragraph wrapper is a core Group.');
    $assert(str_starts_with((string) $group['innerHTML'], '<div'), 'The Group is saved as a div.');
}
$shells = array_values(array_filter($slot['blocks'], $isShell));
$assert(array(0, 1) === array_column($shells, 'form_control_box'), 'Only the provider control boxes stay shells, marked with their control.');
foreach ($shells as $shell) {
    $assert(array('span') === array_column($shell['attrs']['wrappers'], 'tagName'), 'A provider control box keeps its source tag.');
    $assert('core/group' === $slot['blocks'][$shell['parent']]['blockName'], 'A provider control box sits in its paragraph\'s Group.');
}

// Author rules that match by tag still reach the Group.
$assert(1 === preg_match('/blocks-engine-source-p-[a-z0-9-]+/', (string) $paragraphs[0]['attrs']['className'], $marker), 'The Group carries the paragraph\'s tag marker.');
$rule = static fn (string $state, string $declaration): string => '/' . preg_quote($marker[0], '/') . '\)?' . $state . '(?::not\([^)]*\))*\{[^}]*' . preg_quote($declaration, '/') . '/';
$assert(1 === preg_match($rule('(?::not\([^)]*\))*', 'margin:0 0 10px'), $slot['css']), 'p{margin} reaches the Group.');
$assert(1 === preg_match($rule('(?::not\([^)]*\))*', 'padding:3px'), $slot['css']), 'form p{} reaches the Group.');
$assert(1 === preg_match($rule('(?::not\([^)]*\))*:last-child', 'margin-bottom:0'), $slot['css']), 'p:last-child{} reaches the Group.');
$assert(str_contains($slot['css'], ':root :where(.blocks-engine-form-paragraph-frame){margin-block-start:1em;margin-block-end:1em}'), 'A side the author leaves unset keeps the paragraph\'s default margin.');

// Captions, required state and the submit button are the source's.
$controls = $slot['entity']['controls'] ?? array();
$assert(array('your-name', 'msg') === array_slice(array_column($controls, 'name'), 0, 2), 'Controls keep their names and order.');
$assert(true === ($controls[0]['required'] ?? false) && true !== ($controls[1]['required'] ?? false), 'Only the required control is required.');
$content = array_column(array_column($slot['blocks'], 'attrs'), 'content');
$assert(array('Your name (required)', 'Your message') === $content, 'Label text is unchanged: ' . json_encode($content));
$buttons = array_values(array_filter($slot['blocks'], static fn (array $block): bool => 'submit' === ($block['attrs']['type'] ?? null)));
$assert(1 === count($buttons) && 'Send' === $buttons[0]['attrs']['value'], 'The submit button is unchanged.');

// Layered author rules, even a universal reset, beat the default margin.
$layered = $compile('@layer base{*{margin:0}p{color:#123456}}', $contact);
$assert(str_contains($layered['css'], ':root :where(.blocks-engine-form-paragraph-frame){margin-block-start:revert-layer;margin-block-end:revert-layer}'), 'The default margin yields to author layers.');

// A form no provider takes (a sign-in with a field of its own): nothing needs a shell.
$readable = $compile('p{margin:0 0 10px}.wrap{padding:3px}', '<form action="/login" method="post">'
    . '<p><label>User<br><span class="wrap"><input type="text" name="user" required></span></label></p>'
    . '<p><label>Workspace<br><input type="text" name="workspace"></label></p>'
    . '<p><label>Pass<br><span class="wrap"><input type="password" name="pass"></span></label></p>'
    . '<p><input type="submit" value="Sign in"></p></form>');
$assertNoParagraphHoldsBlocks($readable['blocks'], 'readable form');
$assert(array() === array_filter($readable['blocks'], $isShell), 'A readable form has no layout shell.');
$assert(4 === count($frames($readable['blocks'])), 'A readable form keeps each paragraph as a Group.');
$wraps = array_filter($readable['blocks'], static fn (array $block): bool => 'core/group' === $block['blockName'] && in_array('wrap', explode(' ', (string) ($block['attrs']['className'] ?? '')), true));
$assert(2 === count($wraps), 'A readable form keeps each styled inline wrapper as a Group.');
foreach ($wraps as $wrap) {
    $assert(str_contains((string) $wrap['attrs']['className'], 'blocks-engine-form-inline-frame'), 'An inline wrapper stays inline.');
}

// Single-element wrappers and chains, in either order.
$chains = $compile('p{margin:0 0 10px}', '<form action="/contact" method="post">'
    . '<p><span class="wrap"><input type="text" name="a" placeholder="a"></span></p>'
    . '<div class="outer"><p class="inner"><label for="b">B</label><input id="b" name="b"></p></div>'
    . '<div><p><label for="c">C</label><input id="c" name="c"></p></div>'
    . '<p title="keep"><label for="d">D</label><input id="d" name="d"></p>'
    . '<p><button type="submit">Go</button></p></form>');
$assertNoParagraphHoldsBlocks($chains['blocks'], 'chains');
$byClass = static function (string $class) use ($chains): array {
    foreach ($chains['blocks'] as $block) if (in_array($class, explode(' ', (string) ($block['attrs']['className'] ?? '')), true)) return $block;
    return array();
};
$assert('core/group' === ($byClass('outer')['blockName'] ?? null) && 'core/group' === ($byClass('inner')['blockName'] ?? null), 'A division around a paragraph is a Group around a Group.');
$assert('outer' === explode(' ', (string) $chains['blocks'][$byClass('inner')['parent']]['attrs']['className'])[0], 'The chain keeps its source nesting.');
$assert(4 === count($frames($chains['blocks'])), 'Each paragraph a Group can carry is one Group.');
// An attribute a Group cannot carry keeps the shell, saved as a div.
$titled = array_values(array_filter($chains['blocks'], static fn (array $block): bool => 'keep' === ($block['attrs']['wrappers'][0]['attributes']['title'] ?? null)));
$assert(1 === count($titled) && 'div' === $titled[0]['attrs']['wrappers'][0]['tagName'], 'A paragraph a Group cannot carry is a shell saved as a div.');
$assert(str_contains((string) $titled[0]['attrs']['wrappers'][0]['attributes']['class'], 'blocks-engine-form-paragraph-frame'), 'That shell keeps the paragraph\'s default margins.');

// A span around an input and its icon is that field's frame: a Group that
// keeps the span's inline box, also inside a paragraph, and whether the icon
// stands beside the input's own box or inside it.
$icon = '<span class="trail"><svg width="16" height="16" viewBox="0 0 16 16"><path d="M2 5l6 6 6-6"/></svg></span>';
$pills = array(
    'icon beside the entry' => '<span class="pill"><div class="entry"><input id="e" type="text" name="e"></div>' . $icon . '</span>',
    'icon inside the entry' => '<span class="pill"><div class="entry" data-hook="input"><input id="e" type="text" name="e">' . $icon . '</div></span>',
);
foreach ($pills as $where => $pill) foreach (array('div', 'p') as $tag) {
    $case = "$where, in $tag";
    $framed = $compile('.pill{display:flex;border:1px solid #333}.entry{flex:1}.trail{display:flex}', '<form action="/quote" method="post">'
        . "<div class=\"field\"><div class=\"caption\"><label for=\"e\">E</label></div><$tag class=\"slot\">$pill</$tag></div><button type=\"submit\">Go</button></form>");
    $assertNoParagraphHoldsBlocks($framed['blocks'], $case);
    // An entry that frames the input alone is its control box, which the provider replaces.
    $boxed = str_contains($where, 'beside');
    $assert(($boxed ? array('entry') : array()) === array_values(array_map(static fn (array $block): string => $block['attrs']['wrappers'][0]['attributes']['class'], array_filter($framed['blocks'], $isShell))), "$case: no layout shell around the icon.");
    $parents = array();
    foreach ($boxed ? array('pill', 'trail') : array('pill', 'entry', 'trail') as $class) {
        $found = array_filter($framed['blocks'], static fn (array $block): bool => in_array($class, explode(' ', (string) ($block['attrs']['className'] ?? '')), true));
        $assert(1 === count($found) && 'core/group' === current($found)['blockName'], "$case: .$class is one Group.");
        $parents[$class] = array(key($found), current($found)['parent']);
    }
    $assert(str_contains((string) $framed['blocks'][$parents['pill'][0]]['attrs']['className'], 'blocks-engine-form-inline-frame'), "$case: the frame keeps the span's inline box.");
    $assert($parents['trail'][1] === $parents[$boxed ? 'pill' : 'entry'][0], "$case: the icon keeps its place.");
}

// A span around several controls draws one composite control, a shell.
$composite = $compile('.pill{display:flex}', '<form action="/quote" method="post"><label for="n">N</label>'
    . '<span class="pill"><button type="button" aria-label="Select a country code" aria-haspopup="listbox">+1</button><input id="n" name="n" type="tel"></span><button type="submit">Go</button></form>');
$assert(1 === count(array_filter($composite['blocks'], $isShell)), 'A span around several controls stays a shell.');

echo "Form paragraph wrappers import as core Groups.\n";
