<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredInputBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\NativeInputRuntime;

// An unstyled text field is as wide as its `size` characters. Once a form with
// a button input converts to editable blocks instead of the HTML fallback, each
// native input keeps that width attribute, as a textarea keeps `cols`.
$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$flatten = static function (array $blocks) use (&$flatten): array { $out = array(); foreach ($blocks as $block) { $out[] = $block; $out = array_merge($out, $flatten($block['innerBlocks'] ?? array())); } return $out; };

$source = '<style>body{font-family:Arial,sans-serif}input[type=text],textarea{font-family:"Courier New",monospace;font-size:12.5px}</style>'
    . '<main><form name="contact-form"><p></p>Name<br><input class="contact-form-name" id="ContactForm1_contact-form-name" name="name" size="30" type="text">'
    . '<p></p>Message<br><textarea class="contact-form-email-message" id="ContactForm1_contact-form-email-message" name="email-message" cols="25" rows="5"></textarea>'
    . '<p></p><input class="contact-form-button contact-form-button-submit" id="ContactForm1_contact-form-submit" type="button" value="Send"></form></main>';
$result = (new HtmlTransformer())->transform($source)->toArray();
$serialized = $result['serialized_blocks'];
$assert(!str_contains($serialized, '<!-- wp:html'), 'The form converts to editable blocks');
$inputs = array_values(array_filter($flatten($result['blocks']), static fn (array $block): bool => str_ends_with((string) $block['blockName'], '/authored-input') && 'contact-form-name' === ($block['attrs']['className'] ?? null)));
$assert(1 === count($inputs), 'The text field is an authored input');
$assert('30' === ($inputs[0]['attrs']['size'] ?? null), 'The authored input keeps the source size attribute');
$assert(1 === preg_match('/<input[^>]*\bsize="30"[^>]*id="ContactForm1_contact-form-name"|<input[^>]*id="ContactForm1_contact-form-name"[^>]*\bsize="30"/', $serialized), 'The saved input markup keeps size="30": ' . $serialized);
$assert(str_contains($serialized, 'cols="25"'), 'The textarea keeps its cols attribute');

$generator = new AuthoredInputBlockGenerator();
$assert(isset($generator->blockJson('custom')['attributes']['size']), 'The block declares the size attribute');
$assert('<input type="text" size="12">' === $generator->markup(array('type' => 'text', 'size' => '12')), 'Save markup renders size');
$assert('<input type="text">' === $generator->markup(array('type' => 'text', 'size' => '')), 'An absent size is not rendered, so earlier saved blocks stay valid');
$assert(str_contains($generator->assets('custom')['index.js'], "'step','size','src'"), 'The editor serializer renders size');

// The core-field route carries the same width to its front-end native field.
function add_filter($name, $callback, ...$args) { $GLOBALS['input_filter'] = $callback; }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function wp_kses_post($text) { return $text; }
$state = htmlspecialchars(json_encode(array('version' => 1, 'kind' => 'input', 'type' => 'text', 'value' => '', 'defaultValue' => '', 'checked' => false, 'defaultChecked' => false, 'indeterminate' => false)), ENT_QUOTES);
$core = (new HtmlTransformer())->transform('<main><form><label>Name<input class="field" size="30" placeholder="Name" value="" data-blocks-engine-capture-native-control-state="' . $state . '"></label><button type="submit">Go</button></form></main>')->toArray();
$fields = array_values(array_filter($flatten($core['blocks']), static fn (array $block): bool => isset($block['attrs']['metadata']['blocksEngineInput'])));
$assert(1 === count($fields) && '30' === ($fields[0]['attrs']['metadata']['blocksEngineInput']['size'] ?? null), 'The core field metadata keeps size');
eval(\Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RenderMetadataPolicy::source() . NativeInputRuntime::source(array(array('block_markup' => $core['serialized_blocks']))));
$assert(str_contains($GLOBALS['input_filter']('', $fields[0]), ' size="30"'), 'The native field renders size on the front end');
echo "Authored input size regression passed\n";
