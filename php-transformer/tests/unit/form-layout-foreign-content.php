<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormLayoutGraphBuilder;

$build = static function (string $box, string $prefix = ''): array {
    $document = new DOMDocument();
    $document->loadHTML('<form>' . $prefix . '<div id="field" style="display:block"><label for="c">Country</label><div id="box" style="display:flex">' . $box . '</div></div></form>', LIBXML_NOERROR | LIBXML_NOWARNING);
    return (new FormLayoutGraphBuilder())->build($document->getElementsByTagName('form')->item(0), array());
};
$content = static fn (array $graph, string $id): mixed => array_values(array_filter($graph['nodes'], static fn (array $node): bool => $id === ($node['source']['id'] ?? null)))[0]['foreign_content'] ?? null;

$input = '<input id="c" type="text">';
$options = '<div role="listbox"><div role="option">France</div><button>More</button></div>';
$cases = array(
    'a control alone' => array($input, array()),
    'a control and an icon' => array($input . '<span><svg viewBox="0 0 1 1"><title>Open</title><path d="M0 0"/></svg></span>', array()),
    'blank text' => array($input . "\n<span>&#160;&#8203; </span>", array()),
    'its hidden option list' => array($input . '<div hidden data-blocks-engine-capture-listbox-panel="0">' . $options . '</div>', array()),
    'an open option list' => array($input . '<div data-blocks-engine-capture-listbox-panel="0">' . $options . '</div>', array('copy', 'button')),
    'nested copy' => array($input . '<div><p>Help</p></div>', array('copy')),
    'a button whose text is its own' => array('<span><button type="button">+33</button></span>' . $input, array('button')),
    'a label' => array('<label for="c">Country</label>' . $input, array('label')),
    'a link' => array($input . '<a href="/help">Help</a>', array('link')),
    'a select' => array($input . '<select><option>FR</option></select>', array('select')),
);
foreach ( $cases as $name => [ $box, $expected ] ) {
    // The excerpt a fallback carries ends long before the field.
    foreach ( array('', '<div>' . str_repeat('Earlier markup ', 200) . '</div>') as $prefix ) {
        $graph = $build($box, $prefix);
        if ( $expected !== $content($graph, 'box') ) {
            fwrite(STDERR, 'FAIL: ' . $name . ': ' . json_encode($content($graph, 'box')) . PHP_EOL);
            exit(1);
        }
        if ( ! in_array('label', $content($graph, 'field') ?? array(), true) ) {
            fwrite(STDERR, 'FAIL: the outer wrapper holds the label: ' . $name . PHP_EOL);
            exit(1);
        }
    }
    foreach ( $graph['nodes'] as &$node ) unset($node['foreign_content']);
    unset($node);
    FormLayoutGraphBuilder::assertValid($graph);
}

foreach ( array('copy', null, array('text'), array('copy', 'copy'), array('kind' => 'copy')) as $invalid ) {
    $graph = $build($input);
    $graph['nodes'][0]['foreign_content'] = $invalid;
    try {
        FormLayoutGraphBuilder::assertValid($graph);
    } catch (InvalidArgumentException) {
        continue;
    }
    throw new RuntimeException('Invalid foreign content accepted: ' . json_encode($invalid));
}
echo "form layout foreign content passed\n";
