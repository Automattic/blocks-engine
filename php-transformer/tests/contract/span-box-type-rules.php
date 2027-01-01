<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;

// A span that holds a picture lowers to a group. The author's rules for
// `span` must still reach it, in a kept button and in a plain box, whether or
// not the page also has a span that stays text.
$box = EngineMarker::subjectTagClass('span');
foreach (array('button' => 'button type="button"', 'box' => 'div') as $case => $open) {
    foreach (array('', '<p>Some <span>text</span></p>') as $text) {
        $tag = strtok($open, ' ');
        $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' =>
            '<!doctype html><html><head><style>.choice{display:block;width:164px}.choice span{display:block;overflow:hidden;aspect-ratio:1.64}.choice img{width:100%;height:100%;object-fit:cover}</style></head><body><main><p>Hi</p>'
            . $text . "<$open class=\"choice\"><span><img src=\"a.svg\" alt=\"A\" width=\"40\" height=\"20\"></span></$tag></main></body></html>",
        )))->toArray();
        if (1 !== preg_match('/<div class="wp-block-group[^"]*\b' . $box . '\b[^"]*"><!-- wp:image/', $result['serialized_blocks'])) {
            throw new RuntimeException("A span around a picture in a $case must name its source tag: " . $result['serialized_blocks']);
        }
        $css = implode("\n", array_column(array_filter($result['assets'], static fn(array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
        if (1 !== preg_match('/\.choice[^{}]*:where\(\.' . $box . '\)[^{}]*\{[^}]*aspect-ratio:\s*1\.64/', $css)) {
            throw new RuntimeException("The span's ratio must reach its group in a $case: " . $css);
        }
    }
}
echo "span box type rules: passed\n";
