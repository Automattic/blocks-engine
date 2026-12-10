<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once __DIR__ . '/../Support/HeadlessChrome.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

$style = '<style>.search{display:flex;position:absolute;right:0}.search form>*{display:none}'
    . '.search.search-expanded form>*{display:block}.search form>:last-child{color:rgb(12,34,56)}</style>';
$source = '<div class="search"><button class="search-expand">Open</button><div class="section" id="search_top"><div class="widget BlogSearch"><div class="widget-content" role="search"><form action="/search"><div class="search-input"><input aria-label="Search this blog" name="q" placeholder="Search this blog"></div><input class="search-action flat-button" type="submit" value="Search"></form></div></div></div></div>';
$result = (new HtmlTransformer())->transform($style . $source)->toArray();
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === $asset['kind']), 'content'));

// core/search is dynamic. Substitute its frontend structure and intrinsic
// sizing defaults, using the className emitted on the actual search block.
$markup = preg_replace_callback('/<!-- wp:search (\{.*?\}) \/-->/', static function (array $match): string {
    $attrs = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
    if ('button-outside' !== ($attrs['buttonPosition'] ?? null) || ($attrs['showLabel'] ?? true)) {
        throw new RuntimeException('Expected an unlabelled search layout with a submit button.');
    }
    return '<form class="wp-block-search wp-block-search__button-outside ' . htmlspecialchars($attrs['className'], ENT_QUOTES) . '">'
        . '<label for="search-input" class="wp-block-search__label screen-reader-text">Search this blog</label>'
        . '<div class="wp-block-search__inside-wrapper"><input id="search-input" type="search" class="wp-block-search__input">'
        . '<button class="wp-block-search__button wp-element-button">Search</button></div></form>';
}, $result['serialized_blocks'], -1, $searchCount);
if (1 !== $searchCount) {
    throw new RuntimeException('Expected one core/search block: ' . $result['serialized_blocks']);
}
$coreCss = '<style>.wp-block-search__inside-wrapper{display:flex;flex:auto;flex-wrap:nowrap;max-width:100%}'
    . ':where(.wp-block-search__input){flex-grow:1;min-width:3rem}'
    . '.screen-reader-text{clip:rect(1px,1px,1px,1px);position:absolute;width:1px;height:1px;overflow:hidden}</style>';
$measure = <<<'HTML'
<script>
    const search = document.querySelector('.search');
    const wrapper = document.querySelector('.wp-block-search__inside-wrapper, .search-input');
    const button = document.querySelector('.wp-block-search__button, .search-action');
    const capture = () => [getComputedStyle(wrapper).display, getComputedStyle(button).display,
        document.querySelector('#search_top').getBoundingClientRect().width === 0 ? '0px' : 'nonzero'].join(',');
    document.body.dataset.collapsed = capture();
    const label = document.querySelector('.wp-block-search__label');
    document.body.dataset.labelPreserved = !label || getComputedStyle(label).display !== 'none';
    search.classList.add('search-expanded');
    document.body.dataset.expanded = capture();
    document.body.dataset.lastChild = [wrapper, button].map(part => getComputedStyle(part).color === 'rgb(12, 34, 56)').join(',');
</script>
HTML;

$chrome = HeadlessChrome::find(true);
$dir = HeadlessChrome::tempDirectory() . '/search-form-child-' . bin2hex(random_bytes(6));
mkdir($dir);
$file = $dir . '/test.html';
try {
    foreach (array('source' => $style . $source, 'compiled' => $coreCss . '<style>' . $css . '</style>' . $markup) as $case => $html) {
        file_put_contents($file, '<!doctype html>' . $html . $measure);
        foreach (array(768, 1440) as $width) {
            $output = (string) shell_exec(HeadlessChrome::command($chrome) . ' --user-data-dir=' . escapeshellarg($dir . '/profile') . ' --window-size=' . $width . ',800 --dump-dom '
                . escapeshellarg('file://' . $file) . ' 2>/dev/null');
            if (!str_contains($output, 'data-collapsed="none,none,0px"')
                || !str_contains($output, 'data-expanded="block,block,nonzero"')
                || !str_contains($output, 'data-last-child="false,true"')
                || !str_contains($output, 'data-label-preserved="true"')) {
                throw new RuntimeException("Unexpected $case search layout at {$width}px: $output");
            }
        }
    }
} finally {
    shell_exec('rm -rf ' . escapeshellarg($dir));
}
echo "search-form-child-display: ok\n";
