<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

/**
 * Pages of one record type differ in their text and their record ids. Neither
 * is visible to author CSS, so their tables and buttons share one marker.
 *
 * @return array{tables: list<string>, richtext: list<string>}
 */
$markers = static function (string $css, array $records): array {
    $files = array('site.css' => $css);
    foreach ($records as $index => $record) {
        $files['item-' . $index . '.html'] = '<html><head><title>Item ' . $index . '</title><link rel="stylesheet" href="/site.css"></head><body><main><h1>Item ' . $index . '</h1>'
            . '<form method="post" action="/add"><div class="row"><input type="hidden" name="Record" value="1"><button type="submit" data-record="' . $record['id'] . '" class="buy"><span class="busy" role="status" style="display:none"></span><span class="label">Adding</span> Add to list</button></div></form>'
            . '<table class="facts"' . ($record['own'] ?? '') . '>' . ($record['caption'] ?? '') . '<tbody><tr><td>Code</td><td>' . $record['code'] . '</td></tr></tbody></table><p>After.</p></main></body></html>';
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'item-0.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    $found = array('tables' => array(), 'richtext' => array());
    foreach ($plan['pages'] as $page) {
        $markup = (string) ($page['canonical_block_markup'] ?? '');
        if (preg_match('/blocks-engine-table-[0-9a-f]+-\d+/', $markup, $table)) $found['tables'][] = $table[0];
        if (preg_match('/blocks-engine-richtext-[0-9a-f]+-\d+/', $markup, $richtext)) $found['richtext'][] = $richtext[0];
    }
    return $found;
};
$failures = 0;
$assert = static function (bool $ok, string $message, array $found) use (&$failures): void {
    if ($ok) return;
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ' ' . json_encode($found) . "\n");
};
$css = 'table{margin:24px 0;border-collapse:collapse}td{padding:4px 16px}.buy .label{color:red;font-weight:600}';
$records = array(array('id' => '101', 'code' => 'Alpha'), array('id' => '202', 'code' => 'Beta longer'));

$found = $markers($css, $records);
$assert(2 === count($found['tables']) && 1 === count(array_unique($found['tables'])), 'tables that differ only in text share a marker', $found);
$assert(2 === count($found['richtext']) && 1 === count(array_unique($found['richtext'])), 'text in buttons that differ only in an unread data attribute shares a marker', $found);

$found = $markers($css . '[data-record="101"] .label{color:blue}', $records);
$assert(2 === count(array_unique($found['richtext'])), 'a data attribute author CSS reads keeps its value', $found);

$found = $markers($css, array($records[0] + array('caption' => '<caption>Facts</caption>'), $records[1] + array('caption' => '<caption> </caption>')));
$assert(2 === count(array_unique($found['tables'])), 'a blank caption is told apart from a written one', $found);

$found = $markers($css, array($records[0] + array('own' => ' data-focus="0.2"'), $records[1] + array('own' => ' data-focus="0.8"')));
$assert(2 === count(array_unique($found['tables'])), 'an element keeps its own data values, which conversion can read', $found);

if (0 < $failures) exit(1);
fwrite(STDOUT, "record data shared markers tests: passed\n");
