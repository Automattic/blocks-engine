<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// Cards that enter one after another often differ only in an inline delay. The
// replay leaves it in place, so the block keeps it like any other inline delay.
$state = htmlspecialchars((string) json_encode(array(
    'attributes' => array('class' => array('before' => 'reveal', 'after' => 'reveal in')),
    'threshold' => array(0.15), 'rootMargin' => '0px', 'repeat' => false,
)), ENT_QUOTES);
foreach (array(false, true) as $entrance) {
    $result = (new HtmlTransformer())->transform(
        '<style>.reveal{opacity:0;transition:opacity .8s}.reveal.in{opacity:1}</style>'
        . '<main><figure class="reveal in" style="transition-delay:320ms"'
        . ($entrance ? ' data-blocks-engine-capture-viewport-entrance="' . $state . '"' : '')
        . '><img src="https://example.com/photo.jpg" width="300" height="200" alt="Photo"><figcaption>Caption</figcaption></figure></main>',
        array()
    )->toArray();
    $css = implode("\n", array_column($result['assets'] ?? array(), 'content'));
    $carried = (bool) preg_match('/\.be-inline-geometry-[^{]+\{[^}]*transition-delay\s*:\s*320ms/', $css);
    if (!$carried) {
        throw new RuntimeException(($entrance ? 'A replayed entrance' : 'An ordinary element') . ' lost its inline transition delay.');
    }
}
echo "viewport entrance inline transition: ok\n";
