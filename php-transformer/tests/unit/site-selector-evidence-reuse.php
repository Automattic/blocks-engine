<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactFileIndex;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactStylesheets;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// Evidence encodes a file's metadata, so this payload counts evidence builds.
$metadata = new class implements JsonSerializable {
    public int $reads = 0;

    public function jsonSerialize(): string
    {
        ++$this->reads;
        return 'from-metadata';
    }
};
$css = '.before{color:red}.after{color:blue}.from-metadata{color:green}.nowhere{color:gray}';
$page = static fn (string $class): array => array('path' => 'index.html', 'kind' => 'html', 'content' => '<html><body><p class="' . $class . '">Text</p></body></html>');
$files = array(
    $page('before'),
    array('path' => 'states.json', 'kind' => 'json', 'content' => '{}', 'metadata' => array('state' => $metadata)),
    array('path' => 'style.css', 'kind' => 'css', 'content' => $css, 'provenance' => array('projected_from_hash' => 'source')),
);
$stylesheets = new ArtifactStylesheets(new ArtifactFileIndex());

$pruner = $stylesheets->siteSelectorPruner($files);
$assert('.before{color:red}.from-metadata{color:green}' === $pruner->prune($css), 'The pruner keeps only selectors the site evidences.');
$assert($pruner === $stylesheets->siteSelectorPruner($files), 'Unchanged files share one pruner.');

// The same path with other content must not be served the earlier evidence.
$files[0] = $page('after');
$assert('.after{color:blue}.from-metadata{color:green}' === $stylesheets->siteSelectorPruner($files)->prune($css), 'Changed content at the same path changes the pruner.');
$assert('.after{color:blue}.from-metadata{color:green}' === $stylesheets->withoutUnreachableSelectors($files)[2]['content'], 'Published projections are pruned with the current evidence.');
$assert(1 === $metadata->reads, 'An unchanged file contributes evidence without being read again.');

echo "Site selector evidence reuse passed.\n";
