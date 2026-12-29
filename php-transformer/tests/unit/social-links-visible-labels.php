<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// Links in a social region stay ordinary links when the source shows only their
// text: core/social-link would add a service icon. Links that show an icon
// beside their text become core/social-links with that icon.
$glyphs = array_map(
    static fn (string $svg): string => str_replace('<svg ', '<svg width="18" height="18" ', $svg),
    json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/wordpress-social-link-icons.json'), true, 512, JSON_THROW_ON_ERROR)
);
$inline = '.socials a{display:inline-flex;align-items:center;gap:6px}';
// name => [whether an SVG icon precedes each label, whether the row is native social links, extra CSS]
$rows = array(
    'text' => array(false, false, '.socials a{font-size:.86rem}'),
    'text with an inherited size' => array(false, false, ''),
    'text with a decorative arrow' => array(false, false, '.socials a::after{content:"\2197"}'),
    'icon and label' => array(true, true, $inline . '.socials a{font-size:.86rem}'),
    'icon and label with an inherited size' => array(true, true, $inline),
    'icon and label sized by the row' => array(true, true, $inline . '.socials{font-size:20px}'),
    'icon painted by a background' => array(false, true, $inline . '.socials a::before{content:"";width:18px;height:18px;background:url(icon.svg)}'),
    'icon-font glyph from CSS' => array(false, true, $inline . '.socials a::before{content:"\e001"}'),
);
$cases = array();
foreach ($rows as $name => [$icon, $native, $css]) {
    $link = static fn (string $host, string $label): string => '<a href="https://www.' . $host . '.com/example">' . ($icon ? $glyphs[$host] : '') . $label . '</a>';
    $source = '<!DOCTYPE html><style>body{margin:0;font:16px/1.6 Arial}.panel{display:flex;flex-direction:column;align-items:flex-start}.socials{display:flex;flex-wrap:wrap;gap:13px}.socials a{color:#1746a2;text-decoration:none}' . $css . '</style>'
        . '<footer><div class="panel"><p>Follow along</p><div class="socials">' . $link('instagram', 'Instagram') . $link('facebook', 'Facebook') . '</div></div></footer>';
    $result = (new HtmlTransformer())->transform($source)->toArray();
    $markup = (string) $result['serialized_blocks'];
    if ($native !== str_contains($markup, '<!-- wp:social-links')) {
        throw new RuntimeException($name . ': ' . ($native ? 'links that show an icon become core/social-links' : 'text links stay ordinary links'));
    }
    if (!$native && 2 !== preg_match_all('#<a [^>]*href="https://www\.(?:instagram|facebook)\.com/example"[^>]*>(?:Instagram|Facebook)</a>#', $markup)) {
        throw new RuntimeException($name . ': each text link keeps its address and text');
    }
    if ('pass' !== ($result['source_reports']['wp_block_validity']['status'] ?? null)) throw new RuntimeException($name . ': the blocks are valid');
    $cases[$name] = array('source' => $source, 'candidate' => $markup, 'css' => implode("\n", array_column($result['assets'], 'content')), 'measured' => !$native || $icon);
}
if (in_array('--json', $argv, true)) {
    echo json_encode($cases, JSON_THROW_ON_ERROR);
} else {
    echo "Social links with visible labels passed.\n";
}
