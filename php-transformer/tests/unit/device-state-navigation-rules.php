<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$gate = ':where([data-blocks-engine-capture-device-document="desktop"])';
$assert = static function (bool $condition, string $message): void {
    if ( ! $condition ) {
        throw new RuntimeException($message);
    }
};
$convert = static function (string $css, string $scopeClass = ''): string {
    $item = static fn (string $href, string $label): string => '<li class="w"><div class="rc"><a class="item" href="' . $href . '"><span>' . $label . '</span></a></div></li>';
    $result = (new HtmlTransformer())->transform(
        '<html><head><style>.menu{display:flex;list-style:none}' . $css . '</style></head><body>'
        . '<div data-blocks-engine-capture-device-document="desktop" data-blocks-engine-capture-document-scope class="data-blocks-engine-capture-desktop-document' . $scopeClass . '"><main>'
        . '<div id="c"><nav class="root" aria-label="Member"><ul class="menu">' . $item('/a', 'Profile') . $item('/b', 'Comments') . '</ul></nav></div>'
        . '</main></div></body></html>'
    )->toArray();
    $assets = array_filter($result['assets'] ?? array(), static fn (array $asset): bool => str_contains((string) ($asset['content'] ?? ''), 'padding:14px 30px'));

    return implode("\n", array_column($assets, 'content'));
};
/** @return list<string> The selectors of rules declaring `$declaration` on Core's menu link. */
$linkSelectors = static function (string $css, string $declaration): array {
    preg_match_all('/([^{}]+)\{[^{}]*' . preg_quote($declaration, '/') . '[^{}]*\}/', $css, $rules);
    $selectors = array();
    foreach ( $rules[1] as $prelude ) {
        foreach ( preg_split('/,(?![^(]*\))/', $prelude) ?: array() as $selector ) {
            if ( str_contains($selector, '.wp-block-navigation-item__content') ) {
                $selectors[] = trim($selector);
            }
        }
    }

    return $selectors;
};

$rules = $gate . '.phone #c .root .item{padding:14px 20px}' . $gate . ' #c .root .item{padding:14px 30px}';
$css = $convert($rules);
$resting = $linkSelectors($css, 'padding:14px 30px');
$phone = $linkSelectors($css, 'padding:14px 20px');
$assert(1 === count($resting) && 1 === count($phone), 'Both rules reach the native menu link once: ' . $css);
$assert(1 === preg_match('/^:root :where\(\[[a-z-]+="desktop"\]\)\.phone (.+)$/', $phone[0], $match), 'The device state stays a live predicate: ' . $phone[0]);
$assert(':root ' . $match[1] === $resting[0], 'It adds only its own class to the resting rule\'s weight: ' . $css);
$assert(str_contains($css, '.phone #c .root .item'), 'The authored spelling stays for elements that keep their source identity: ' . $css);

// The document already wears the class: the ordinary projection owns the rule.
$assert(array() === array_filter($linkSelectors($convert($rules, ' phone'), 'padding:14px 20px'), static fn (string $selector): bool => str_contains($selector, '.phone')), 'A class the document has is no device state.');

// Without the capture's document gate the class is unknown ancestry.
$assert(array() === $linkSelectors($convert('.phone #c .root .item{padding:14px 20px}' . $gate . ' #c .root .item{padding:14px 30px}'), 'padding:14px 20px'), 'An ungated absent class is not projected.');

echo "device-state-navigation-rules: ok\n";
