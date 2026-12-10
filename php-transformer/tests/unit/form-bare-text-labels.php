<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Blogger ContactForm uses bare captions and marker spans, without required attributes.
$html = <<<'HTML'
<!doctype html><html><body><main>
<form name="contact-form">
  <p></p> Name <br> <input name="name" type="text">
  <p></p> Email <span style="font-weight: bolder">*</span> <br> <input name="email" type="text">
  <p></p> Message <span style="font-weight: bolder">*</span> <br> <textarea name="email-message"></textarea>
  <input type="button" value="Send">
</form>
</main></body></html>
HTML;

$result = (new ArtifactCompiler())->compile(array('files' => array(array('path' => 'index.html', 'kind' => 'html', 'content' => $html))))->toArray();
$form = array();
$controls = array();
$readable = array();
foreach ( $result['fallbacks'] as $fallback ) {
    if ( 'contact-form' === ($fallback['form']['name'] ?? null) ) {
        $form = $fallback['form'];
        $controls = array_column($fallback['controls'], null, 'name');
        $readable = $fallback['readable_blocks'][0]['innerBlocks'] ?? array();
        break;
    }
}

foreach ( array('name' => array('Name', null), 'email' => array('Email ', '*'), 'email-message' => array('Message ', '*')) as $name => [$label, $marker] ) {
    $control = $controls[$name] ?? array();
    if ( $label !== ($control['label'] ?? null) || $marker !== ($control['required_text'] ?? null)
        || false === ($control['label_visible'] ?? true) || isset($control['required']) ) {
        fwrite(STDERR, 'FAIL: expected a visible caption and its authored marker for ' . $name . ': ' . json_encode($control) . PHP_EOL);
        exit(1);
    }
}

$captions = array_column(array_column($readable, 'form_field'), 'label');
if ( array('Name', 'Email *', 'Message *', '') !== $captions ) {
    fwrite(STDERR, 'FAIL: readable fields must carry their captions: ' . json_encode($captions) . PHP_EOL);
    exit(1);
}
foreach ( $readable as $block ) {
    if ( '*' === ($block['attrs']['content'] ?? null) ) {
        fwrite(STDERR, 'FAIL: found a stray required marker paragraph' . PHP_EOL);
        exit(1);
    }
}

foreach ( array('context_before', 'context_after', 'unrepresented_context') as $position ) {
    if ( ! empty($form[$position]) ) {
        fwrite(STDERR, 'FAIL: field captions must not repeat as context copy: ' . json_encode($form[$position]) . PHP_EOL);
        exit(1);
    }
}
