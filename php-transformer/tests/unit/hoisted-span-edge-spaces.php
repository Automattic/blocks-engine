<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A styling span around the whole text is hoisted onto the paragraph. Spaces
// at its edges are painted when the source preserves them: a centered caption
// moves by half a space when they are lost.
foreach (array(
    'break-spaces' => array('.w{white-space:break-spaces}', ' Tour Autonome '),
    'pre-wrap' => array('.w{white-space:pre-wrap}', ' Tour Autonome '),
    'collapsed' => array('', 'Tour Autonome'),
    'reset on the host' => array('.w{white-space:pre-wrap}.c{white-space:normal}', 'Tour Autonome'),
) as $label => [$css, $expected]) {
    foreach (array('figcaption', 'p') as $tag) {
        $html = "<style>.c{text-align:center}{$css}</style><main><div class=\"w\"><{$tag} class=\"c\"><span style=\"color:red\"> Tour Autonome </span></{$tag}></div></main>";
        $result = (new HtmlTransformer())->transform($html)->toArray();
        if (1 !== preg_match('~<p [^>]*>([^<]*)</p>~', $result['serialized_blocks'], $match) || $expected !== $match[1]) {
            throw new RuntimeException("{$label} {$tag}: expected " . json_encode($expected) . ' in ' . $result['serialized_blocks']);
        }
        if ('pass' !== ($result['source_reports']['wp_block_validity']['status'] ?? '')) throw new RuntimeException("{$label} {$tag}: invalid blocks");
    }
}
echo "hoisted-span-edge-spaces: ok\n";
