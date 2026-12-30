<?php
declare(strict_types=1);

$compile = static function (string $font): array {
    return json_decode((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/native-button-control-font-fixture.php') . ' ' . escapeshellarg($font)), true, 512, JSON_THROW_ON_ERROR);
};
$fixture = $compile('');
if ( ! str_contains($fixture['candidate'], 'wp:button') ) {
    throw new RuntimeException('Native button must remain an editable core/button.');
}
foreach ( array('font-family', 'font-size', 'font-weight') as $property ) {
    if ( ! str_contains($fixture['css'], $property . ':revert') ) {
        throw new RuntimeException('Missing UA control font fallback: ' . $property);
    }
}
foreach ( array('font:inherit', 'font:20px Georgia', 'font-family:Verdana;font-size:20px') as $font ) {
    $authored = $compile($font);
    if ( str_contains($authored['css'], 'font-family:revert') || str_contains($authored['css'], 'font-size:revert') ) {
        throw new RuntimeException('Authored typography must not receive a UA fallback: ' . $font);
    }
}
// `inherit` is only valid as the whole value of `font`, so browsers drop the
// shorthand and the button keeps its UA size, weight and line height.
$invalid = $compile('font:600 13px/1.4 inherit;font-family:inherit');
preg_match('/<!-- wp:button (\{.*?\}) -->/', $invalid['candidate'], $button);
$typography = json_decode($button[1] ?? '', true, 512, JSON_THROW_ON_ERROR)['style']['typography'] ?? array();
if ( isset($typography['fontSize']) || isset($typography['fontWeight']) || '1.4' === ($typography['lineHeight'] ?? '')
    || ! str_contains($invalid['css'], 'font-size:revert') || ! str_contains($invalid['css'], 'font-weight:revert') ) {
    throw new RuntimeException('A font shorthand browsers drop must not style the button: ' . json_encode($typography));
}
// The fallback outranks author rules, so it must not hide a conditional weight.
$conditional = $compile('}@media(max-width:600px){.watch{font-weight:600}}.watch{color:#fff');
if ( str_contains($conditional['css'], 'font-weight:revert') ) {
    throw new RuntimeException('A weight stated under a media query must not receive a UA fallback.');
}
fwrite(STDOUT, "Native button control font tests passed\n");
