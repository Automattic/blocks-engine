<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// A container whose links one descendant rule paints (`.meta a`) owns that
// colour as its link colour control. The colour is also a palette preset (the
// muted note uses it), so the control names the preset: a Global Styles
// palette edit then reaches the links, and no block keeps a literal equal to
// a preset (literal_preset_color).
$css = 'body{margin:0;color:#1a1a1a;background:#fff}h1{color:#772f3b}a{color:inherit}'
    . '.meta{font-size:14px}.meta a{color:rgba(26,26,26,.4)}.note{color:rgba(26,26,26,.4)}'
    . '.byline a{color:#772f3b}';
$html = '<!doctype html><html><head><style>' . $css . '</style></head><body><main><h1>Post title</h1>'
    . '<div class="meta"><a href="/author/">Author name</a> <a href="/2024/01/">January 2024</a></div>'
    . '<div class="byline"><a href="/about/">About the author</a></div>'
    . '<p class="note">A muted note.</p><p>Body copy.</p></main></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];

$palette = array();
foreach ($plan['writes'] as $write) {
    if ('theme.json' === $write['target_path']) $palette = array_column(json_decode($write['payload']['data'], true, 512, JSON_THROW_ON_ERROR)['settings']['color']['palette'], 'color', 'slug');
}
$markup = $plan['pages'][0]['canonical_block_markup'];

foreach (array('meta' => 'rgba(26,26,26,.4)', 'byline' => '#772f3b') as $class => $source) {
    $assert(1 === preg_match('/<!-- wp:group (\{(?:(?!-->).)*"className":"' . $class . '"(?:(?!-->).)*\}) -->\s*<div class="([^"]*)"/s', $markup, $group), 'The .' . $class . ' container imports as core/group: ' . $markup);
    $link = json_decode($group[1], true, 512, JSON_THROW_ON_ERROR)['style']['elements']['link']['color']['text'] ?? null;
    $assert(is_string($link) && 1 === preg_match('/^var:preset\|color\|([a-z0-9-]+)$/', $link, $slug), 'The .' . $class . ' link colour names its palette preset: ' . json_encode($link));
    $preset = (string) ($palette[$slug[1]] ?? '');
    if (str_starts_with($preset, 'color-mix(')) {
        // A derived tint: color-mix(in srgb, var(--wp--preset--color--<base>) N%, transparent).
        $assert(1 === preg_match('/--wp--preset--color--([a-z0-9-]+)\)\s+(\d+)%/', $preset, $mix), 'The tint names its base preset: ' . $preset);
        $rgba = CssColor::parse((string) ($palette[$mix[1]] ?? ''));
        $preset = null === $rgba ? '' : sprintf('rgba(%d,%d,%d,%s)', $rgba[0], $rgba[1], $rgba[2], rtrim(rtrim(number_format(((int) $mix[2]) / 100, 2), '0'), '.'));
    }
    $assert(CssColor::parse($source) === CssColor::parse($preset), 'The .' . $class . ' preset paints the source link colour ' . $source . ', got ' . json_encode($palette[$slug[1]] ?? null));
    $assert(in_array('has-link-color', explode(' ', $group[2]), true), 'The saved .' . $class . ' group keeps has-link-color.');
}

$metrics = $plan['theme']['design_system']['metrics'];
$assert(0 === ($metrics['literal_preset_color_count'] ?? null), 'No colour attribute stores a literal equal to a preset: ' . json_encode($plan['theme']['design_system']['literal_preset_colors'] ?? null));

echo "Link colour preset binding contract passed.\n";
