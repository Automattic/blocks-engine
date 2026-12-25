<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;

$assert = static function (bool $ok, string $message): void {
    if (! $ok) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};
$compile = static function (string $attributes, string $style = ''): array {
    $html = '<style>' . $style . '</style><div class="field-item"><table ' . $attributes . '><tbody>'
        . '<tr><th>Name</th><th>Year</th></tr><tr><td>Andrei Shchegrov</td><td>1995</td></tr>'
        . '<tr><td>Yinglei Yu</td><td>1996</td></tr></tbody></table></div><p>after</p>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
    $css = implode("\n", array_column(array_filter($result['assets'] ?? array(), static fn (array $asset): bool => str_ends_with($asset['path'], '.css')), 'content'));
    return array($result['serialized_blocks'], $css);
};

foreach (array('left', 'right') as $align) {
    list($markup, $css) = $compile('align="' . $align . '" border="0" cellpadding="0" cellspacing="0"', 'table{border-collapse:collapse;border-spacing:0;width:70%}');
    $assert(1 === preg_match('/\b(blocks-engine-table-[a-z0-9-]+)/', $markup, $match), 'table has a scoped marker');
    $scope = '.' . $match[1];
    $assert(str_contains($css, $scope . '>table{border-collapse:collapse;border-spacing:0;width:100%}') && str_contains($css, $scope . '{width:70%}'), 'author table width sizes the figure, which the table fills');
    $assert(str_contains($css, $scope . '>table th,' . $scope . '>table td{padding:0px}'), 'zero cellpadding survives for headers and data cells');
    $assert(str_contains($css, $scope . '{float:' . $align . '}'), 'the whole figure floats beside following content');
    $assert(str_contains($css, $scope . '{width:70%}') && str_contains($css, $scope . '>table{width:100%}'), 'percentage float width resolves against the original container, not twice');
    $assert('pass' === (new Runtime())->validateBlockSerialization($markup)['status'], 'presentation leaves editor-valid core/table markup');
}
foreach (array('8' => '8px', '2.5' => '2.5px', '-1' => '1px', 'bad' => '1px', '0; color:red' => '1px') as $input => $expected) {
    list($markup, $css) = $compile('cellpadding="' . $input . '"');
    $assert(str_contains($css, '{padding:' . $expected . '}'), 'cellpadding validation: ' . $input);
}
// Without `cellpadding`, cells get the browser's 1px instead of core's .5em (#7035).
// Author padding follows that table-wide rule and is at least as specific.
$authorCell = '>table>tbody>tr:nth-child(n)>:is(td,th):nth-child(n)';
$inlineCell = '>table>tbody>tr:nth-child(1)>td:nth-child(1)';
foreach (array(
    'no padding'          => array('', '', 'height:16pt', '1px', null, ''),
    'author td padding'   => array('', 'td{padding:8px}', '', '1px', $authorCell, 'padding:8px'),
    'author zero reset'   => array('', '*{padding:0}', '', '1px', $authorCell, 'padding:0'),
    'author one side'     => array('', 'td{padding-left:8px}', '', '1px', $authorCell, 'padding-left:8px'),
    'inline padding'      => array('', '', 'padding:3px', '1px', $inlineCell, 'padding:3px!important'),
    'cellpadding'         => array('cellpadding="4"', '', '', '4px', null, ''),
) as $case => list($attributes, $style, $cellStyle, $default, $selector, $declaration)) {
    $html = '<style>' . $style . '</style><table cellspacing="0" ' . $attributes . ' style="border-collapse:collapse;width:600px"><tbody>'
        . '<tr><td style="' . $cellStyle . '">Department Chair</td><td>Kaplinghat</td></tr><tr><td>Vice Chair</td><td>Rajaraman</td></tr></tbody></table>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
    $css = implode("\n", array_column(array_filter($result['assets'] ?? array(), static fn (array $asset): bool => str_ends_with($asset['path'], '.css')), 'content'));
    $assert(1 === preg_match('/\b(blocks-engine-table-[a-z0-9-]+)/', $result['serialized_blocks'], $match), $case . ': table has a scoped marker');
    $scope = '.' . $match[1];
    $defaultAt = strpos($css, $scope . '>table th,' . $scope . '>table td{padding:' . $default . '}');
    $assert(false !== $defaultAt, $case . ': table-wide cell padding is ' . $default);
    if (null === $selector) {
        $assert(1 === substr_count($css, 'padding'), $case . ': no other rule pads the cells');
        continue;
    }
    $found = preg_match('/' . preg_quote($scope . $selector, '/') . '[^{}]*\{[^}]*' . preg_quote($declaration, '/') . '[;}]/', $css, $author, PREG_OFFSET_CAPTURE);
    $assert(1 === $found && $author[0][1] > $defaultAt, $case . ': source padding overrides the default');
}
list($markup, $css) = $compile('style="width:750px" align="left" cellpadding="0"');
$assert(str_contains($css, '{width:750px}'), 'inline width sizes floated figure');
list($markup, $css) = $compile('cellpadding="0"', 'td{padding:12px}');
$assert(str_contains($css, 'padding:12px'), 'author cell padding remains projected');
fwrite(STDOUT, "Table source presentation tests passed.\n");
