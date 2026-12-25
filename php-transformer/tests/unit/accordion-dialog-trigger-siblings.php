<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

/**
 * Sibling buttons that each open a dialog are not the rows of an accordion.
 *
 * A capture that keeps one copy of a sign-in button per device puts such
 * buttons side by side. As accordion rows they lose their own box and label
 * styles, so the row grows and moves everything below it.
 */

$failures = array();
$row = static fn (string $id, string $class, string $trigger, string $panel): string => '<div id="' . $id . '" class="' . $class . '">'
    . '<button class="open" aria-expanded="false" aria-controls="' . $id . '-panel"' . $trigger . '><span class="label">Sign in</span></button>'
    . '<div id="' . $id . '-panel" hidden' . $panel . '><p>Bakery account</p></div></div>';
$transform = static fn (string $class, string $trigger, string $panel): string => (string) ( new HtmlTransformer() )->transform(
    '<div class="' . $class . '">' . $row('wide', 'login-item', $trigger, $panel) . $row('tablet', 'login-item', $trigger, $panel) . '</div>'
)->toArray()['serialized_blocks'];

foreach ( array( 'bar', 'accordion' ) as $class ) {
    foreach ( array(
        'popup trigger' => array( ' aria-haspopup="dialog"', '' ),
        'dialog panel'  => array( '', ' role="dialog"' ),
        'modal panel'   => array( '', ' aria-modal="true"' ),
    ) as $name => $attributes ) {
        $markup = $transform($class, ...$attributes);
        if ( str_contains($markup, '<!-- wp:accordion') || 2 > substr_count($markup, 'Sign in') ) {
            $failures[] = "{$class}, {$name}: each button must stay a button. Got: {$markup}";
        }
    }
    if ( 2 !== substr_count($transform($class, '', ''), '<!-- wp:accordion-item ') ) {
        $failures[] = "{$class}: buttons that expand a panel in place must stay an accordion.";
    }
}

if ( array() !== $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "accordion-dialog-trigger-siblings: ok\n";
