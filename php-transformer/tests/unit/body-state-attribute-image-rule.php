<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A page keeps its state on the body, as a class or as a data attribute, and
// shows the one picture that belongs to it. The rule that hides the others
// reaches the image inside its generated figure, so the rule that shows this
// one must reach it too.
foreach (array('class="winter"' => '.winter', 'data-season="winter"' => '[data-season=winter]') as $attribute => $scope) {
    $html = '<!doctype html><html><head><style>[data-for]{display:none}' . $scope . ' [data-for=winter]{display:block}.dish{width:100%}</style></head><body ' . $attribute . '><main><div>'
        . '<img class="dish" data-for="spring" src="spring.png" width="10" height="10" alt="Spring"><img class="dish" data-for="winter" src="winter.png" width="10" height="10" alt="Winter">'
        . '</div></main></body></html>';
    $result = (new HtmlTransformer())->transform($html)->toArray();
    $css = implode("\n", array_column(array_filter($result['assets'], static fn (array $a): bool => 'css' === ($a['kind'] ?? '')), 'content'));
    foreach (array('none', 'block') as $display) {
        if (1 !== preg_match('/blocks-engine-attribute-[^{}]*> ?img[^{}]*\{display:' . $display . '\}/', $css)) {
            throw new RuntimeException('With ' . $attribute . ' the `display:' . $display . '` rule must reach the image: ' . $css);
        }
    }
}
echo "body state attribute image rule: passed\n";
