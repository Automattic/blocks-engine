<?php
declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A formless group submits only what a script reads from it. Unnamed fields
// with no messaging field carry no submission a form provider could host.
$cases = array(
    'unnamed amount and add button' => array('<label for="amount">Enter amount:</label><div class="input-group"><input type="text" value="250" id="amount" data-blocks-engine-capture-native-control-state="{&quot;version&quot;:1,&quot;kind&quot;:&quot;input&quot;,&quot;type&quot;:&quot;text&quot;,&quot;value&quot;:&quot;250&quot;,&quot;defaultValue&quot;:&quot;250&quot;,&quot;checked&quot;:false,&quot;defaultChecked&quot;:false,&quot;indeterminate&quot;:false}"><span>kr.</span></div><button type="submit" data-price="250"><span>Add</span></button>', false),
    'named field'                   => array('<label for="amount">Enter amount:</label><input type="text" name="amount" id="amount"><button type="submit">Add</button>', true),
    'unnamed contact fields'        => array('<label for="e">Email</label><input type="email" id="e"><label for="m">Message</label><textarea id="m"></textarea><button type="submit">Send</button>', true),
    // One plain action button with no submit word still submits a contact group.
    'contact fields, plain button'  => array('<input type="text" id="e"><label for="e">Email address</label><input type="text" id="n"><label for="n">Name</label><textarea id="m"></textarea><label for="m">Message</label><button type="button">Brand A</button>', true),
);
foreach ($cases as $name => [$group, $routes]) {
    $out = (new HtmlTransformer())->transform('<main><h1>Give</h1><div class="row"><p>Donation</p><div class="form-group">' . $group . '</div></div></main>')->toArray();
    $form = array_values(array_filter($out['fallbacks'] ?? array(), static fn (array $f): bool => 'html_form_fallback' === ($f['diagnostic_code'] ?? '')));
    if ($routes !== (array() !== $form)) {
        throw new RuntimeException("$name: expected " . ($routes ? 'a' : 'no') . " form-provider finding.\n" . json_encode($form));
    }
    if (! $routes && ! str_contains($out['serialized_blocks'], '/authored-input') && ! str_contains($out['serialized_blocks'], '"blocksEngineInput"')) {
        throw new RuntimeException("$name: the captured field stays a native input.");
    }
    foreach (array('Enter amount:', 'Email') as $label) {
        if (str_contains($group, $label) && ! str_contains($out['serialized_blocks'], $label)) {
            throw new RuntimeException("$name: lost \"$label\".");
        }
    }
}
// The contact group's lone closing button is reported as its submit, so a
// form provider maps it to the form's submit button.
$out = (new HtmlTransformer())->transform('<main><div class="row"><div class="col">' . $cases['contact fields, plain button'][0] . '</div></div></main>')->toArray();
$form = current(array_filter($out['fallbacks'] ?? array(), static fn (array $f): bool => 'html_form_fallback' === ($f['diagnostic_code'] ?? '')));
$types = array_column(is_array($form) ? $form['controls'] : array(), 'type', 'tag');
if ('submit' !== ($types['button'] ?? null)) {
    throw new RuntimeException('contact fields, plain button: the closing button is the submit control.');
}
// A dropdown button chooses a value; the group's action is the button after it.
$out = (new HtmlTransformer())->transform('<main><div class="step"><div class="fields"><label for="e">Email</label><input type="email" id="e"><label for="n">Name</label><input id="n"><div><label>Referrer type</label><button type="button" role="combobox" aria-expanded="false">Select type...</button></div></div><div class="actions"><button type="button">Continue</button></div></div></main>')->toArray();
$form = current(array_filter($out['fallbacks'] ?? array(), static fn (array $f): bool => 'html_form_fallback' === ($f['diagnostic_code'] ?? '')));
$buttons = array_column(array_filter(is_array($form) ? $form['controls'] : array(), static fn (array $control): bool => 'button' === $control['tag']), 'type', 'text');
if (array('Select type...' => 'button', 'Continue' => 'submit') !== $buttons) {
    throw new RuntimeException('a dropdown button is not the submit control: ' . json_encode($buttons));
}
echo "Script-driven pseudo-form passed.\n";
