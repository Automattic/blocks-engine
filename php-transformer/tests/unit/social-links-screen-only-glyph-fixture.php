<?php
declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Each item names its link through a clipped screen-reader label placed before
// the painted SVG, inside an inline-block row whose items share one line.
$item = static fn (string $service): string => '<span class="item" role="listitem"><a class="icon" href="https://www.' . $service . '.com/example/">'
    . '<span class="sr-only">' . ucfirst($service) . '</span>'
    . '<svg aria-hidden="true" viewBox="0 0 24 24" data-blocks-engine-capture-glyph-color="#ffffff"><path d="M0 0h24v24H0z"></path></svg></a></span>';
$source = '<style>'
    . '.sr-only{position:absolute;top:-10000em;width:1px;height:1px;margin:-1px;padding:0;overflow:hidden;clip:rect(0,0,0,0);border:0}'
    . '.bar{font-size:0;line-height:1}'
    . '.bar .social-icons{display:inline-block;width:100%;word-spacing:15px}'
    . '.bar .social-icons .item{display:inline-block}'
    . '.icon{display:inline-flex;font-size:18px;width:18px;height:18px;fill:#fff}'
    . '.icon svg{width:1em;height:1em}'
    . '</style><div class="bar"><div class="social-icons" role="list">' . $item('facebook') . $item('instagram') . $item('tiktok') . '</div></div>';

$result = (new ArtifactCompiler())->compile(array('generated_html' => $source))->toArray();
$blocks = (string) $result['serialized_blocks'];
$css = implode("\n", array_map(
    static fn (array $asset): string => (string) ($asset['content'] ?? ''),
    array_filter($result['assets'], static fn (array $asset): bool => str_ends_with((string) ($asset['path'] ?? ''), '.css'))
));

return array('source' => $source, 'candidate' => $blocks, 'css' => $css);
