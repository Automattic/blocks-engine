<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A page whose content sits in a deep run of boxes that each paint something:
// all of them are needed, and each stays a core Group an owner can edit.
$levels = 34;
$paragraphs = array_map(static fn (int $number): string => 'Paragraph ' . $number, range(1, 12));
$body = '<p>' . implode('</p><p>', $paragraphs) . '</p>';
$css = '';
for ($level = $levels; $level > 0; --$level) {
    $body = '<div class="box-' . $level . '">' . $body . '</div>';
    $css .= '.box-' . $level . '{padding:' . $level . 'px}';
}
$html = '<!doctype html><html><head><title>Deep</title><style>' . $css . '</style></head><body><main><h1>Deep page</h1>' . $body . '</main></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
$markup = $result['source_reports']['wordpress_site_plan']['pages'][0]['canonical_block_markup'];

if (str_contains($markup, 'layout-shell')) {
    throw new RuntimeException('Nesting depth must not fold wrappers into a layout shell: ' . $markup);
}
preg_match_all('~<!-- wp:(\S+)~', $markup, $names);
if (array() !== array_diff($names[1], array('group', 'heading', 'paragraph'))) {
    throw new RuntimeException('A deep page of plain boxes must hold core blocks only: ' . implode(', ', array_unique($names[1])));
}
preg_match_all('~<!-- wp:group \{"className":"box-(\d+)~', $markup, $boxes);
if (range(1, $levels) !== array_map('intval', $boxes[1])) {
    throw new RuntimeException('Every box must stay its own Group, in source order: ' . implode(', ', $boxes[1]));
}
preg_match_all('~<p[^>]*>([^<]*)</p>~', $markup, $copy);
if ($paragraphs !== $copy[1]) {
    throw new RuntimeException('The content must stay intact: ' . implode(', ', $copy[1]));
}
echo "Deep wrapper chain core groups contract passed.\n";
