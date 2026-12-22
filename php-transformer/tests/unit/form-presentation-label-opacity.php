<?php
declare(strict_types=1);

/**
 * A source mutes a form label's text with `opacity`, on the label or on the
 * text element inside a choice label. The presentation graph reports it on
 * the label role, so a provider label paints the same muted text.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormPresentationGraphBuilder;

$failures = 0;
$assert = static function (bool $ok, string $message, mixed $detail = null) use (&$failures): void {
    if ( ! $ok ) {
        ++$failures;
        fwrite(STDERR, 'FAIL: ' . $message . ' - ' . json_encode($detail) . PHP_EOL);
    }
};

$html = '<main><form action="/contact" method="post">'
    . '<div><label class="muted" for="name">Name</label><input id="name" name="name" type="text"></div>'
    . '<div><label class="plain" for="email">Email</label><input id="email" name="email" type="email"></div>'
    . '<label class="consent"><input type="checkbox" name="consent"><span class="consent-text">I agree to receive messages.</span></label>'
    . '<label class="box"><input type="checkbox" name="terms"><span class="box-text">I accept the terms.</span></label>'
    . '<button type="submit" class="send"><span class="caption">Send</span></button>'
    . '</form></main>';
$css = '.muted{font-size:14px;opacity:.6}.plain{font-size:14px}.consent{display:flex;align-items:flex-start}.consent-text{font-size:13px;opacity:.8}.box{opacity:.5}.box-text{font-size:13px}.caption{opacity:.7}'
    . '@media (max-width:40rem){.consent-text{opacity:.9}}';
$graph = (new HtmlTransformer())->transform($html, array( 'source' => 'fixture', 'static_css' => $css ))->toArray()['fallbacks'][0]['presentation_graph'] ?? array();
$rows = array_column($graph['controls'] ?? array(), null, 'index');
$sources = static fn (array $role): array => array_column(array_filter($role['provenance'] ?? array(), static fn (array $fact): bool => in_array('opacity', $fact['properties'], true)), 'selector');

$assert('.6' === ($rows[0]['label']['styles']['opacity'] ?? null), 'a label reports its own opacity', $rows[0]['label'] ?? null);
$assert(! isset($rows[1]['label']['styles']['opacity']), 'a label without opacity reports none', $rows[1]['label'] ?? null);
$assert('.8' === ($rows[2]['label']['styles']['opacity'] ?? null), 'a choice label reports the opacity of its text element', $rows[2]['label'] ?? null);
$assert(array( '.consent-text' ) === array_values($sources($rows[2]['label'] ?? array())), 'the opacity names the rule that sets it', $rows[2]['label'] ?? null);
$assert(! isset($rows[2]['control']['styles']['opacity']), 'the checkbox keeps its own paint', $rows[2]['control'] ?? null);
$assert(isset($rows[3]['label']['styles']['font_size']) && ! isset($rows[3]['label']['styles']['opacity']), 'a label that wraps its control leaves its own opacity to the field box', $rows[3]['label'] ?? null);
$assert(! isset($rows[4]['control']['styles']['opacity']), 'a button does not take its caption opacity', $rows[3]['control'] ?? null);
$variants = array_values(array_filter($graph['variants'] ?? array(), static fn (array $variant): bool => 'label' === $variant['role'] && 2 === $variant['index']));
$assert('.9' === ($variants[0]['style_patch']['opacity'] ?? null), 'conditional opacity is a label variant', $graph['variants'] ?? null);
try {
    FormPresentationGraphBuilder::assertValid($graph);
} catch (InvalidArgumentException $error) {
    $assert(false, 'the graph is valid', $error->getMessage());
}

if ( 0 < $failures ) {
    exit(1);
}
fwrite(STDOUT, "Form label opacity passed.\n");
