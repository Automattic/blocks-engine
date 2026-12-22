<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CapturedCollectionProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
$files = require __DIR__ . '/../fixtures/collection-component.php';
$files[0]['content'] = str_replace(
    ['id="filter-0"', '>Alpha</button>'],
    ['id="filter-0" class="tab active"', '><span class="icon-16"><svg viewBox="0 0 24 24"><path d="M0 0L12 12"/></svg></span>Alpha</button>'],
    $files[0]['content']
);
$result = (new CapturedCollectionProjector())->project($files);
$compiled = (new HtmlTransformer())->transform($result['files'][0]['content'])->toArray();
$blocks = $compiled['serialized_blocks'];
$document = new DOMDocument();
@$document->loadHTML($blocks);
$reset = $document->getElementById('filter-0');
$alpha = $document->getElementById('filter-1');
if (!$reset || !$alpha || !$alpha->hasAttribute('data-wp-on--click')) {
    throw new RuntimeException('The ordinary collection must retain its filter controls.');
}
if (str_contains($reset->getAttribute('class'), 'active') || $alpha->getElementsByTagName('svg')->length) {
    throw new RuntimeException('Ordinary filters must not freeze the initial class or unwrap a wrapper-sized icon.');
}
