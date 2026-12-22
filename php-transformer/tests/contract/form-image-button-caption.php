<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Form metadata carries no images, so a button whose caption is a picture is
// rebuilt from its name. An icon-only button still paints no caption.
$cases = array(
    'named by alt'      => array( '<button><img src="send.png" alt="Send"></button>', 'Send', 'Send' ),
    'named by title'    => array( '<button title="Send"><img src="send.png" alt=""></button>', 'Send', 'Send' ),
    'text beside image' => array( '<button><img src="send.png" alt="Envelope">Send</button>', 'Send', 'Send' ),
    'inline SVG icon'   => array( '<button aria-label="Send"><svg aria-hidden="true"></svg></button>', 'Send', '' ),
);
foreach ( $cases as $name => list($button, $text, $painted) ) {
    $result = (new ArtifactCompiler())->compile(array(
        'entrypoint' => 'index.html',
        'files'      => array( 'index.html' => '<!doctype html><html><body><main><form method="post" action="/send"><input name="name">' . $button . '</form></main></body></html>' ),
    ))->toArray();
    $submit = array();
    foreach ( $result['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array() as $declaration ) {
        foreach ( 'forms' === ($declaration['type'] ?? '') ? $declaration['payload']['entities'] : array() as $entity ) {
            foreach ( $entity['controls'] ?? array() as $control ) {
                if ( 'submit' === ($control['type'] ?? '') ) $submit = $control;
            }
        }
    }
    $actual = array( $submit['text'] ?? null, $submit['visible_text'] ?? $submit['text'] ?? null );
    if ( array( $text, $painted ) !== $actual ) {
        fwrite(STDERR, "FAIL {$name}: expected name and caption " . json_encode(array( $text, $painted )) . ', got ' . json_encode($actual) . "\n");
        exit(1);
    }
}

echo "Form image button caption contract passed.\n";
