<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A form sent from script by a link with no destination has no button, so
// without its submit the imported form cannot be sent. Any other link in a
// form stays a link.
$submits = static function (string $body): array {
    $result = (new ArtifactCompiler())->compile(array(
        'entrypoint' => 'index.html',
        'files'      => array( 'index.html' => '<!doctype html><html><body><main><form method="post" action="/contacto">' . $body . '</form></main></body></html>' ),
    ))->toArray();
    $found = array();
    foreach ( $result['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array() as $declaration ) {
        if ( 'forms' !== ($declaration['type'] ?? '') ) continue;
        foreach ( $declaration['payload']['entities'] as $entity ) {
            foreach ( $entity['controls'] ?? array() as $control ) {
                if ( 'submit' === ($control['type'] ?? '') ) $found[] = ($control['tag'] ?? '') . ':' . ($control['text'] ?? '');
            }
        }
    }

    return $found;
};

$fields = '<input name="nombre" placeholder="Nombre"><textarea name="mensaje"></textarea>';
$cases = array(
    'text link'                    => array( '<div class="submit-btn-wrapper"><a class="submit-btn" href="#">Enviar</a></div>', array( 'a:Enviar' ) ),
    'image link named by title'    => array( '<div class="submit-btn-wrapper"><a class="submit-btn" href="#" title="Enviar"><img src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" alt=""></a></div>', array( 'a:Enviar' ) ),
    'link beside a native button'  => array( '<a class="submit-btn" href="#">Enviar</a><button type="submit">Send</button>', array( 'button:Send' ) ),
    'link with a destination'      => array( '<a class="submit-btn" href="/gracias">Enviar</a>', array() ),
    'link that is not a submit'    => array( '<a class="legal" href="#">Aviso legal</a>', array() ),
    'two candidates'               => array( '<a class="submit-btn" href="#">Enviar</a><a class="submit-btn" href="#">Enviar copia</a>', array() ),
);
foreach ( $cases as $name => list($link, $expected) ) {
    $actual = $submits($fields . $link);
    if ( $expected !== $actual ) {
        fwrite(STDERR, "FAIL {$name}: expected " . json_encode($expected) . ', got ' . json_encode($actual) . "\n");
        exit(1);
    }
}

echo "Form submit link contract passed.\n";
