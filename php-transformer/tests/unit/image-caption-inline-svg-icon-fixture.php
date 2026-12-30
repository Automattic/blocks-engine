<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$source = (string) file_get_contents(dirname(__DIR__) . '/fixtures/image-caption-inline-svg-icon.html');
$result = (new HtmlTransformer())->transform($source, array())->toArray();
$candidate = (string) ($result['serialized_blocks'] ?? '');
$css = '';
foreach ( $result['assets'] ?? array() as $asset ) {
    if ( 'css' === ($asset['kind'] ?? '') ) {
        $css .= "\n" . ($asset['content'] ?? '');
    } elseif ( 'svg' === ($asset['kind'] ?? '') && '' !== (string) ($asset['path'] ?? '') ) {
        // Materialized icons are files on a real site; inline them here.
        $candidate = str_replace('src="' . $asset['path'] . '"', 'src="data:image/svg+xml;base64,' . base64_encode((string) ($asset['content'] ?? '')) . '"', $candidate);
    }
}
echo json_encode(array('source' => $source, 'candidate' => $candidate, 'css' => $css), JSON_THROW_ON_ERROR);
