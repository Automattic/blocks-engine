<?php
declare(strict_types=1);

/**
 * A field label the source keeps in the layout but hides with
 * `height:0;visibility:hidden` (a field named by its placeholder or
 * aria-label) stays unpainted: the presentation graph reports the label's
 * resolved `visibility`, so a provider label and the required marker inside it
 * do not paint where the source paints nothing.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormPresentationGraphBuilder;

$failures = 0;
$passes = 0;
$assert = static function (bool $ok, string $message, string $detail = '') use (&$failures, &$passes): void {
    if ( $ok ) {
        ++$passes;
        return;
    }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ( '' !== $detail ? ' - ' . $detail : '' ) . PHP_EOL);
};

$page = (string) file_get_contents(__DIR__ . '/../fixtures/form-label-visibility-hidden.html');
$css = '';
$html = (string) preg_replace_callback('#<style[^>]*>(.*?)</style>#is', static function (array $match) use (&$css): string {
    $css .= $match[1];
    return '';
}, $page);
$graph = static function (string $extraCss = '') use ($html, $css): array {
    return (new HtmlTransformer())->transform($html, array( 'source' => 'fixture', 'static_css' => $css . $extraCss ))->toArray()['fallbacks'][0]['presentation_graph'] ?? array();
};
$rows = static fn (array $presentation): array => array_column($presentation['controls'] ?? array(), null, 'index');
$properties = static fn (array $role): array => array_merge(array(), ...array_map(static fn (array $fact): array => $fact['properties'], $role['provenance'] ?? array()));
$valid = static function (array $presentation, string $name) use ($assert): void {
    try {
        FormPresentationGraphBuilder::assertValid($presentation);
        $assert(true, $name . ': graph is valid');
    } catch (InvalidArgumentException $error) {
        $assert(false, $name . ': graph is valid', $error->getMessage());
    }
};

// The hidden label reports its visibility beside the box it keeps; the visible one reports none.
$presentation = $graph();
$row = $rows($presentation);
$hidden = $row[1]['label'] ?? array();
$assert('hidden' === ($hidden['styles']['visibility'] ?? null), 'a visibility-hidden label reports its visibility', json_encode($hidden));
$assert('0' === ($hidden['styles']['height'] ?? null), 'the hidden label keeps its zero height', json_encode($hidden));
$assert(in_array('visibility', $properties($hidden), true), 'the label visibility carries provenance', json_encode($hidden['provenance'] ?? null));
$assert(! isset($row[0]['label']['styles']['visibility']), 'a visible label reports no visibility', json_encode($row[0]['label'] ?? null));
$assert(! isset($row[1]['required_marker']['styles']['visibility']), 'a marker that declares none inherits its label visibility', json_encode($row[1]['required_marker'] ?? null));
$valid($presentation, 'hidden label');

// A marker that shows itself inside a hidden label reports its own visibility.
$presentation = $graph('.field-label.is-placeholder .marker{visibility:visible}');
$marker = $rows($presentation)[1]['required_marker'] ?? array();
$assert('visible' === ($marker['styles']['visibility'] ?? null), 'a marker reports its own visibility', json_encode($marker));
$valid($presentation, 'visible marker');

// A label hidden only at some widths is a label variant under the same vocabulary.
$presentation = $graph('@media (max-width:40rem){.field-label{visibility:hidden}}');
$variants = array_values(array_filter($presentation['variants'] ?? array(), static fn (array $variant): bool => 'label' === $variant['role'] && 0 === $variant['index']));
$assert('hidden' === ($variants[0]['style_patch']['visibility'] ?? null), 'conditional label visibility is a label variant', json_encode($presentation['variants'] ?? array()));
$valid($presentation, 'conditional label visibility');

// Clips stay owned by choice controls (label opacity: form-presentation-label-opacity.php).
$presentation = $graph('.field-label{clip:auto;clip-path:inset(50%)}');
$styles = $rows($presentation)[0]['label']['styles'] ?? array();
$assert(array() === array_intersect_key($styles, array_flip(array( 'clip', 'clip_path' ))), 'a label reports no clip facts', json_encode($styles));
$tampered = $presentation;
foreach ( $tampered['controls'] as &$controlRow ) {
    if ( 0 === $controlRow['index'] ) {
        $controlRow['label']['styles']['clip_path'] = 'inset(50%)';
        $controlRow['label']['provenance'][0]['properties'][] = 'clip-path';
    }
}
unset($controlRow);
try {
    FormPresentationGraphBuilder::assertValid($tampered);
    $assert(false, 'a label clip fact is rejected');
} catch (InvalidArgumentException $expected) {
    $assert(true, 'a label clip fact is rejected');
}

if ( 0 < $failures ) {
    fwrite(STDERR, "form presentation label visibility FAILED: {$passes} passed, {$failures} failed\n");
    exit(1);
}
echo "form presentation label visibility passed: {$passes} assertions\n";
