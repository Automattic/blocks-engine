<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assertions = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$assertions): void {
    ++$assertions;
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL . $detail . PHP_EOL);
        exit(1);
    }
};

// A form degraded to readable content keeps the authored text around its
// controls: form structure is the controls and their containers, everything
// else is content at its source position.
$markup = (string) ((new HtmlTransformer())->transform(
    '<form class="enquiry"><p class="intro">We reply within a day.</p><div class="field"><label for="name">Name</label><input id="name" name="name"></div><div class="note"><p>Your data stays private.</p></div><button type="submit">Send</button></form>'
)->toArray()['serialized_blocks'] ?? '');

$intro = strpos($markup, 'We reply within a day.');
$field = strpos($markup, 'id="name"');
$note = strpos($markup, 'Your data stays private.');
$submit = strpos($markup, 'type="submit"');
$assert(false !== $intro, 'An intro paragraph inside a readable form survives conversion.', $markup);
$assert(false !== $note, 'A note container inside a readable form survives conversion.', $markup);
$assert(false !== $field && false !== $submit, 'The readable control and the submit control are still converted.', $markup);
$assert($intro < $field && $field < $note && $note < $submit, 'Flow content keeps its source position among the controls.', $markup);
$assert(1 === substr_count($markup, '>Name<') + substr_count($markup, '>Name (required)<'), 'A control label is carried once, by its control, not again as flow content.', $markup);

$wrapped = (string) ((new HtmlTransformer())->transform(
    '<form><div class="row"><label class="field"><span class="caption">Message</span><textarea name="m"></textarea></label></div><button type="submit">Send</button></form>'
)->toArray()['serialized_blocks'] ?? '');
$assert(1 >= substr_count($wrapped, 'Message'), 'Text inside a wrapping label belongs to its control and is not converted again as flow content.', $wrapped);

// A `<br>` between block boxes is an empty line inside a form as it is outside
// one, including beside a wrapper chain that folds into one shell. A `<br>`
// that ends a caption's line is not.
$breaks = (new HtmlTransformer())->transform(
    '<style>body{line-height:24px}.terms{line-height:18px}</style><form method="post"><div class="outer"><div class="field"><label>Name</label><br><input name="n" type="text"></div><br></div><div class="terms"><label><input type="checkbox" name="a" value="a"> I agree</label><div class="clear"></div><br><p>Terms text</p></div><button type="submit">Send</button></form>'
)->toArray();
$heights = array();
array_walk_recursive($breaks['fallbacks'][0]['readable_blocks'], static function (mixed $value, string|int $key) use (&$heights): void {
    if ( 'height' === $key ) $heights[] = $value;
});
$assert(array('24px', '18px') === $heights, 'Each blank line between boxes of a form keeps its height, and a caption line break adds none.', (string) json_encode($heights));

// A form or fieldset the author lays out as a flex column stays CSS-owned like
// any author layout container. A core flex layout would add
// align-items:flex-start and shrink every field to its content width.
$cardResult = (new HtmlTransformer())->transform(
    '<form style="display:flex;flex-direction:column;gap:18px;padding:28px"><fieldset style="display:flex;flex-direction:column;gap:8px;border:0"><legend>Topic</legend><label><input type="radio" name="t" value="a">A</label><label><input type="radio" name="t" value="b">B</label></fieldset><label style="display:flex;flex-direction:column;gap:6px">Message<textarea name="m"></textarea></label><button type="submit">Send</button></form>'
)->toArray();
$card = (string) ($cardResult['serialized_blocks'] ?? '');
preg_match_all('/<!-- wp:group (\{.*?\}) -->/', $card, $groups);
$assert(2 <= count($groups[1]) && str_contains($groups[1][0], '"tagName":"form"'), 'The flex form and its fieldset each convert to a group.', $card);
foreach (array_slice($groups[1], 0, 2) as $json) {
    $attrs = json_decode($json, true);
    $assert(! isset($attrs['layout']) && str_contains((string) ($attrs['className'] ?? ''), 'blocks-engine-css-owned-layout'), 'An author flex form container keeps its layout CSS-owned.', $json);
}
$assert(str_contains(json_encode($cardResult['assets'] ?? array(), JSON_UNESCAPED_SLASHES), 'flex-direction:column !important;gap:18px'), 'The form carries its authored column and gap.', $card);

// A form kept as a runtime island ships its readable tree for a provider to
// put on the page. That tree's generated layout classes need their rules in
// the page stylesheet, though the page markup holds only the island.
$islandResult = (new HtmlTransformer())->transform(
    '<form method="post" style="display:flex;flex-direction:column;gap:22px;padding:28px;border:1px solid #ccc;border-radius:24px"><div style="display:flex;gap:16px"><label style="display:flex;flex-direction:column;gap:6px">Name<input name="n"></label><label style="display:flex;flex-direction:column;gap:6px">Email<input type="email" name="email"></label></div><label style="display:flex;flex-direction:column;gap:6px">Message<textarea name="m"></textarea></label><button type="submit">Send</button></form>'
)->toArray();
$islandRoot = (string) ($islandResult['fallbacks'][0]['readable_blocks'][0]['attrs']['className'] ?? '');
$islandCss = implode("\n", array_column(array_filter($islandResult['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$assert(1 === preg_match('/be-inline-geometry-[0-9a-f]{16}/', $islandRoot, $islandClass), 'The island form readable root carries a generated layout class.', $islandRoot);
$assert(str_contains($islandCss, '.' . ($islandClass[0] ?? '') . '{display:flex !important;flex-direction:column !important;gap:22px !important}'), 'The readable root layout rule reaches the page stylesheet.', $islandCss);

// Provider substitution consumes readable_blocks, not the original hidden DOM.
// A trap-only field box disappears; a box shared with a real field survives.
foreach (array(false, true) as $shared) {
    $trap = '<label for="extra">extra</label><input id="extra" name="extra" type="text" tabindex="-1">';
    $name = '<div><label for="name">Name</label><input id="name" name="name" type="text"></div>';
    $html = $shared
        ? '<form><div class="shared-field-box"><label for="extra">extra</label><input id="extra" name="extra" type="text" tabindex="-1" aria-hidden="true" style="display:none">' . $name . '</div><button type="submit">Send</button></form>'
        : '<form><div class="trap-only-box" style="opacity:0;position:absolute;z-index:-999;pointer-events:none">' . $trap . '</div>' . $name . '<button type="submit">Send</button></form>';
    $result = (new HtmlTransformer())->transform($html)->toArray();
    $tree = $result['fallbacks'][0]['readable_blocks'] ?? array();
    $json = (string) json_encode($tree, JSON_UNESCAPED_SLASHES);
    $assert(array() !== $tree, 'The form emits a readable substitution tree.', $json);
    $assert(! str_contains($json, 'extra'), 'The readable tree omits the trap label and input.', $json);
    $assert(! str_contains($json, 'trap-only-box'), 'The readable tree omits the trap-only container.', $json);
    $assert(str_contains($json, '"anchor":"name"') && str_contains($json, '"form_field":{"kind":"control","label":"Name"}'), 'The real Name field stays in the readable tree.', $json);
    $assert(str_contains($json, 'Send') && str_contains($json, 'submit'), 'The submit stays in the readable tree.', $json);
    if ($shared) {
        $assert(str_contains($json, 'shared-field-box'), 'A container shared with a real control stays.', $json);
    }
}

// The layout graph's node bound limits serialized evidence, not the readable
// tree: every control of a long form keeps its form_control_index.
$rows = '';
for ($i = 0; $i < 86; $i++) {
    $rows .= '<div class="row"><div class="cell"><div class="box"><div class="field"><label for="f' . $i . '">F' . $i . '</label><input id="f' . $i . '" name="f' . $i . '" type="text"></div></div></div></div>';
}
$long = (new HtmlTransformer())->transform('<form><div class="list">' . $rows . '</div><button type="submit">Send</button></form>')->toArray()['fallbacks'][0] ?? array();
$indexes = array();
$walk = static function (array $block) use (&$walk, &$indexes): void {
    if (isset($block['form_control_index'])) $indexes[] = $block['form_control_index'];
    foreach ($block['innerBlocks'] ?? array() as $inner) $walk($inner);
};
foreach ($long['readable_blocks'] ?? array() as $block) $walk($block);
sort($indexes);
$assert(87 === count($long['controls'] ?? array()) && range(0, 86) === $indexes, 'Every control of a long form is indexed exactly once in the readable tree.', json_encode($indexes));
$assert(true === ($long['layout_graph']['truncated'] ?? null) && 512 === $long['layout_graph']['limits']['nodes'] && count($long['layout_graph']['nodes']) <= $long['layout_graph']['limits']['nodes'], 'The serialized layout graph keeps its node bound.');

echo 'Readable form flow content tests: ' . $assertions . ' passed' . PHP_EOL;
