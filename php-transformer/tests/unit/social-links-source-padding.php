<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

set_error_handler(static function (int $level, string $message): bool {
    throw new ErrorException($message, 0, $level);
}, E_WARNING | E_NOTICE);
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$convert = static function (string $source) use ($assert): array {
    $result = (new HtmlTransformer())->transform($source)->toArray();
    $markup = $result['serialized_blocks'];
    $assert(1 === substr_count($markup, '<!-- wp:social-links ') && 3 === substr_count($markup, '<!-- wp:social-link '), 'The row stays native social links');
    $assert('pass' === ($result['source_reports']['wp_block_validity']['status'] ?? ''), 'The native row stays valid');
    return array('source' => $source, 'candidate' => $markup, 'css' => implode("\n", array_column($result['assets'], 'content')));
};

$bare = file_get_contents(dirname(__DIR__) . '/fixtures/social-links-source-padding.html');
$rule = static fn (string $css): string => str_replace('.icon::before', $css . "\n.icon::before", $bare);
$sources = array(
    'no padding declared' => $bare,
    'zero from a reset' => $rule('*{padding:0}'),
    'class rule' => $rule('.social-item{padding:2px 7px}'),
    'competing rules' => $rule('.social-icons .social-item{padding:2px 7px}.social-item{padding:9px}'),
    'conditional only' => $rule('@media(max-width:600px){.social-item{padding:3px}}'),
    'logical longhand' => $rule('.social-item{padding-inline:6px}'),
    'type selector' => $rule('a{padding:3px 6px}'),
    'universal selector' => $rule('*{padding:2px}.social-item *{padding:0}'),
    'zero-weight selector' => $rule(':where(.social-item){padding:3px 6px}'),
    'important' => $rule('.social-item{padding:3px 6px!important}.social-icons .social-item{padding:1px}'),
    'layered' => $rule('@layer base{.social-item{padding:3px 6px}}'),
    'layered under a media query' => $rule('@layer base{@media(max-width:600px){.social-item{padding-left:3px}}}'),
    'unlayered over layered' => $rule(':where(.social-item){padding:1px}@layer base{.social-icons .social-item{padding:3px 6px}}'),
    'custom property' => $rule(':root{--gap:4px}.social-item{padding:var(--gap)}'),
    'inline style' => str_replace('class="social-item"', 'class="social-item" style="padding:4px"', $bare),
    'inline style without a stylesheet' => preg_replace('#<style>.*</style>#s', '', str_replace('class="social-icons"', 'class="social-icons" style="display:flex"', $bare)),
    'wrapped links' => str_replace(array('<a ', '</a>'), array('<span><a ', '</a></span>'), $bare),
);
$cases = array_map($convert, $sources);
$reset = ':root :where(.blocks-engine-social-source-box)>a,:root button:where(.blocks-engine-social-source-box){padding:0}';
foreach ($cases as $name => $case) {
    $assert(3 === substr_count($case['candidate'], 'blocks-engine-social-source-box'), 'Every link carries its source box: ' . $name);
    $assert(str_contains($case['css'], $reset), 'Core\'s default link padding is reset below every author rule: ' . $name);
}

// Markup with no styles at all says nothing about the source box.
$unstyled = $convert(preg_replace('#<style>.*</style>#s', '', $bare));
$assert(!str_contains($unstyled['candidate'] . $unstyled['css'], 'blocks-engine-social-source-box'), 'An unstyled row keeps core\'s default padding');

if (in_array('--json', $argv, true)) {
    echo json_encode($cases, JSON_THROW_ON_ERROR);
} else {
    echo "Social links source padding passed.\n";
}
