<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// An image caption is one run of inline text: lines a caption sets with block
// tags stay their own blocks under the picture instead of joining up.
$cases = array(
    'heading over text' => array('<h3>Banded sleeve</h3>Forearm', true),
    'two paragraphs' => array('<p>Banded sleeve</p><p>Forearm</p>', true),
    'two lines in one wrapper' => array('<div><div>Banded sleeve</div><div>Forearm</div></div>', true),
    'one wrapped line' => array('<p>Banded sleeve</p>', false),
    'inline text' => array('<strong>Banded sleeve</strong><br>Forearm', false),
);
foreach ( $cases as $name => [ $caption, $stacked ] ) {
    $result = ( new ArtifactCompiler() )->compile(array(
        'entrypoint' => 'index.html',
        'files' => array(
            array('path' => 'index.html', 'content' => '<main><h1>Work</h1><figure><img src="bag.jpg" alt="Bag" width="400" height="300"><figcaption>' . $caption . '</figcaption></figure></main>'),
            array('path' => 'bag.jpg', 'content' => 'x'),
        ),
    ))->toArray();
    $markup = (string) ( $result['serialized_blocks'] ?? '' );
    if ( ! str_contains($markup, '<!-- wp:image') || str_contains($markup, 'sleeveForearm') || $stacked === str_contains($markup, '<figcaption') ) {
        throw new RuntimeException("$name: caption lines are wrong.\n$markup");
    }
}

echo "Figure caption lines passed\n";
