<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$result = (new HtmlTransformer())->transform(
    '<style>label{display:grid;gap:8px;color:#123456cc}'
    . '@media(max-width:600px){label.adaptive{color:#654321}}</style>'
    . '<form method="post"><label>Name<input name="name"></label>'
    . '<label class="adaptive">Email<input type="email" name="email"></label>'
    . '<label for="note">Note</label><input id="note" name="note">'
    . '<button type="submit">Send</button></form>'
)->toArray();
$form = current(array_filter($result['fallbacks'], static fn (array $fallback): bool => 'html_form_fallback' === ($fallback['diagnostic_code'] ?? null)));
$group = $form['readable_blocks'][0]['innerBlocks'][0] ?? array();
if ('core/group' !== ($group['blockName'] ?? null)
    || '#123456cc' !== ($group['attrs']['style']['color']['text'] ?? null)
    || !str_contains($group['innerHTML'] ?? '', 'wp-block-group has-text-color ')
    || !str_contains($group['innerHTML'] ?? '', 'style="color:#123456cc"')) {
    throw new RuntimeException('The wrapping label’s field group must save its original translucent text color.');
}
$presentation = $form['presentation_graph'];
$rows = array_column($presentation['controls'], null, 'index');
if ('inherit' !== ($rows[0]['label']['styles']['color'] ?? null) || '8px' !== ($rows[0]['label']['styles']['gap'] ?? null)) {
    throw new RuntimeException('The provider caption must inherit color from its field group without losing its layout facts.');
}
if ('#123456cc' !== ($rows[1]['label']['styles']['color'] ?? null)
    || '#123456cc' !== ($rows[2]['label']['styles']['color'] ?? null)
    || !array_filter($presentation['variants'], static fn (array $row): bool => 1 === $row['index'] && 'label' === $row['role'] && '#654321' === ($row['style_patch']['color'] ?? null))) {
    throw new RuntimeException('Responsive wrapping labels and separate labels must retain their provider presentation.');
}
echo "Wrapping form label color passed\n";
