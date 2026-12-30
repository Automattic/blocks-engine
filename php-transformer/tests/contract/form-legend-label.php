<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$html = <<<'HTML'
<!doctype html><html><body><main><form>
<fieldset class="form-item fields phone" id="ph">
<legend id="ph-w"><div class="title"><div><span>Phone</span><span class="description required">(required)</span></div></div><p class="description">Phone</p></legend>
<div class="field"><label class="caption" for="ph-in"><div><div class="caption-text"></div></div></label><input id="ph-in" aria-labelledby="ph-w" aria-required="true" type="text" name="fullPhone" placeholder="(###) ###-####"></div>
</fieldset>
<div class="form-item field email required"><label for="em" class="title"><div><div><span>Email</span><span class="description required">(required)</span></div></div></label><p class="description">Email</p><input id="em" aria-required="true" type="email" name="email"></div>
<button type="submit">Submit</button>
</form></main></body></html>
HTML;

$result = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => $html),
))->toArray();
$controls = array();
foreach ($result['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array() as $declaration) {
    if ('forms' !== ($declaration['type'] ?? null)) continue;
    foreach ($declaration['payload']['entities'] ?? array() as $entity) {
        foreach ($entity['controls'] ?? array() as $control) {
            $controls[$control['name'] ?? ''] = $control;
        }
    }
}
foreach (array('fullPhone' => 'Phone', 'email' => 'Email') as $name => $label) {
    if ($label !== ($controls[$name]['label'] ?? null) || true !== ($controls[$name]['required'] ?? null)) {
        fwrite(STDERR, 'Expected title-only required field ' . $name . '; got ' . json_encode($controls[$name] ?? null) . "\n");
        exit(1);
    }
}
$blocks = $result['serialized_blocks'];
// The fieldset caption retains both its title and description, but only once.
// The control summaries separately retain their visible required markers.
$text = strip_tags(preg_replace('/<!--.*?-->/s', '', $blocks) ?? '');
if (3 !== substr_count($text, 'Phone') || 3 !== substr_count($text, '(required)')) {
    fwrite(STDERR, 'Expected one legend caption plus the control label; got ' . $blocks . "\n");
    exit(1);
}
echo "Legend-labelled fields share label normalization and emit one caption.\n";

// The provider renders a fieldset's caption as a paragraph. A legend has no
// user-agent block margins, so the caption must not gain the paragraph's.
$result = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => '<!doctype html><html><head><style>p{margin:0 0 1em}</style></head><body><main><form action="/send" method="post">'
        . '<fieldset><legend class="cap">Name</legend><label for="a">First</label><input id="a" name="a"><label for="b">Last</label><input id="b" name="b"></fieldset>'
        . '<button type="submit">Send</button></form></main></body></html>'),
))->toArray();
$group = $result['fallbacks'][0]['readable_blocks'][0]['innerBlocks'][0] ?? array();
$classes = explode(' ', $group['form_field']['label_attributes']['className'] ?? '');
$css = implode("\n", array_column($result['assets'] ?? array(), 'content'));
if (array('cap', 'blocks-engine-lowered-paragraph') !== $classes || ! str_contains($css, 'p.blocks-engine-lowered-paragraph){margin-block-start:0;margin-block-end:0}')) {
    fwrite(STDERR, 'Expected the legend caption without paragraph margins; got ' . json_encode($group['form_field'] ?? $group) . "\n");
    exit(1);
}

// The same holds for a legend that captions a stepper outside any form.
$result = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => '<!doctype html><html><head><style>p{margin:0 0 1em}</style></head><body><main><fieldset><legend class="cap">Amount</legend>'
        . '<button type="button">-</button><input type="number" value="1" aria-label="Amount"><button type="button">+</button></fieldset></main></body></html>'),
))->toArray();
if (!str_contains($result['serialized_blocks'], '<p class="cap blocks-engine-lowered-paragraph">Amount</p>')) {
    fwrite(STDERR, 'Expected the standalone legend caption without paragraph margins; got ' . $result['serialized_blocks'] . "\n");
    exit(1);
}
