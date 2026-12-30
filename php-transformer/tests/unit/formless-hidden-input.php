<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$failures = array();
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if ( ! $condition ) $failures[] = $message;
};
$value = 'Zk3vQ9tL2mX7cB5nR8wY1sD4fG6hJ0pA+Ue/Ki9Oq2T1';
$hidden = static function (string $attributes) use ($value): string {
    $state = array('version' => 1, 'kind' => 'input', 'type' => 'hidden', 'value' => $value, 'defaultValue' => $value, 'checked' => false, 'defaultChecked' => false, 'indeterminate' => false);
    return '<input type="hidden" ' . $attributes . ' value="' . $value . '" data-blocks-engine-capture-native-control-state="' . htmlspecialchars(json_encode($state, JSON_THROW_ON_ERROR)) . '">';
};
$compile = static fn (string $body, array $files = array()): string => (string) ((new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => '<!doctype html><html><head><title>Page</title></head><body><main><p>Copy</p>' . $body . '</main></body></html>') + $files,
))->toArray()['serialized_blocks'] ?? '');

$formless = $compile($hidden('id="page-key"'));
$assert(str_contains($formless, 'Copy'), 'the page copy stays');
$assert(! str_contains($formless, 'authored-input'), 'a hidden input outside a form is not a block');
$assert(! str_contains($formless, $value), 'its value is not published');

$inForm = $compile('<form action="/find" method="get">' . $hidden('name="scope"') . '<input type="text" name="q"><select name="kind"><option>One</option></select><button>Find</button></form>');
$assert(str_contains($inForm, 'name="scope"') && str_contains($inForm, $value), 'a hidden input inside a form keeps its field and value');

$owned = $compile('<form id="find" action="/find" method="get"><input type="text" name="q"><select name="kind"><option>One</option></select><button>Find</button></form>' . $hidden('name="scope" form="find"'));
$assert(str_contains($owned, 'name="scope"') && str_contains($owned, 'form="find"'), 'a hidden input that names its form stays');

$read = $compile($hidden('id="page-key"') . '<script src="app.js"></script>', array('app.js' => 'fetch("/chart?key=" + document.getElementById("page-key").value);'));
$assert(str_contains($read, 'id="page-key"'), 'a hidden input that a kept script reads stays');

if ( array() !== $failures ) {
    fwrite(STDERR, implode("\n", array_map(static fn (string $message): string => 'FAIL: ' . $message, $failures)) . "\n");
    exit(1);
}
echo "Formless hidden input tests passed\n";
