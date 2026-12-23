<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A button whose caption is a picture reports that picture, as markup that
// names its published asset, and its own name as the text that stands in for
// it. An icon-only button still paints no caption.
$png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
$cases = array(
    'named by alt'      => array( '<button><img src="../media/send.png" alt="Send"></button>', 'Send', 'Send', true ),
    'named by title'    => array( '<button title="Send"><img src="../media/send.png" alt=""></button>', 'Send', 'Send', true ),
    'submit link'       => array( '<a class="submit-btn" href="#" title="Send"><img src="../media/send.png" alt=""></a>', 'Send', 'Send', true ),
    'text beside image' => array( '<button><img src="../media/send.png" alt="Envelope">Send</button>', 'Send', 'Send', false ),
    'inline SVG icon'   => array( '<button aria-label="Send"><svg aria-hidden="true"></svg></button>', 'Send', '', false ),
);
foreach ( $cases as $name => list($button, $text, $painted, $pictured) ) {
    $plan = (new ArtifactCompiler())->compile(array(
        'entrypoint' => 'index.html',
        'files'      => array(
            'index.html'         => '<!doctype html><html><body><main><h1>Home</h1><a href="contact/">Contact</a></main></body></html>',
            'contact/index.html' => '<!doctype html><html><body><main><form method="post" action="/send"><input name="name">' . $button . '</form></main></body></html>',
            'media/send.png'     => $png,
        ),
    ))->toArray()['source_reports']['wordpress_site_plan'] ?? array();
    $submit = array();
    foreach ( $plan['runtime_declarations'] ?? array() as $declaration ) {
        foreach ( 'forms' === ($declaration['type'] ?? '') ? $declaration['payload']['entities'] : array() as $entity ) {
            foreach ( $entity['controls'] ?? array() as $control ) {
                if ( 'submit' === ($control['type'] ?? '') ) $submit = $control;
            }
        }
    }
    $asset = current(array_filter($plan['reference_tokens'] ?? array(), static fn (array $token): bool => 'media/send.png' === $token['source_path'])) ?: array();
    $token = '{{wordpress-site-plan:asset:' . ($asset['token'] ?? 'missing') . '}}';
    $functions = current(array_filter($plan['writes'] ?? array(), static fn (array $write): bool => 'functions.php' === $write['target_path']))['payload']['data'] ?? '';
    $expected = array( $text, $painted, $pictured ? '<img src="' . $token . '" alt="Send">' : null );
    $actual = array( $submit['text'] ?? null, $submit['visible_text'] ?? $submit['text'] ?? null, $submit['image'] ?? null );
    if ( $expected !== $actual ) {
        fwrite(STDERR, "FAIL {$name}: expected name, caption and picture " . json_encode($expected) . ', got ' . json_encode($actual) . "\n");
        exit(1);
    }
    // The form may be published in a template, which resolves tokens at runtime.
    if ( $pictured && ! str_contains($functions, $token) ) {
        fwrite(STDERR, "FAIL {$name}: the theme's runtime map does not resolve the picture.\n");
        exit(1);
    }
}

echo "Form image button caption contract passed.\n";
