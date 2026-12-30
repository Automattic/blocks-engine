<?php
declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A "Register" submit on a form that asks for a password names an account,
// not a paid registration: it keeps readable blocks like its sign-in sibling
// instead of being frozen as core/html. Without a password, "Register" stays
// a commerce submission signal and the form stays preserved.
$failures = array();
$assert = static function (bool $condition, string $label) use (&$failures): void {
    if ( ! $condition ) $failures[] = 'FAIL: ' . $label;
};
$transform = static fn (string $html): array => (new HtmlTransformer())->transform($html, array())->toArray();
$rawForm = static fn (array $result): bool => 1 === preg_match('/<!-- wp:html -->\s*<form/', $result['serialized_blocks'] ?? '');
$formFinding = static function (array $result): array {
    foreach ( $result['fallbacks'] ?? array() as $finding ) {
        if ( 'html_form_fallback' === ($finding['diagnostic_code'] ?? '') ) return $finding;
    }
    return array();
};

// Reduced from an account registration panel: free-text entries with bare
// labels, a password, a select filled at runtime, and a "Registration" submit.
$account = '<form id="account-register">
  <div><label>Member Code *</label><input id="code" required placeholder="e.g. M-09"></div>
  <div><label>Full Name *</label><input id="name" required></div>
  <div><label>Create Password *</label><input type="password" id="pass" required minlength="4"></div>
  <div><label>Group *</label><select id="group"></select></div>
  <div><label>Stream *</label><select id="stream"><option value="A">Stream A</option><option value="B">Stream B</option></select></div>
  <button type="submit">Complete Registration</button>
</form>';
$result = $transform($account);
$assert(! $rawForm($result), 'account registration form is not preserved as core/html');
$assert(str_contains($result['serialized_blocks'] ?? '', '"tagName":"form"'), 'account registration form keeps a readable form group');
$assert('login' === ($formFinding($result)['form_intent'] ?? ''), 'account registration form keeps its login intent finding');

foreach ( array( 'Register', 'Registration' ) as $label ) {
    $result = $transform('<form><label>Name</label><input id="n"><label>Password</label><input type="password" id="p"><label>Group</label><select id="g"><option>A</option></select><button type="submit">' . $label . '</button></form>');
    $assert(! $rawForm($result), "password form with a {$label} submit is not core/html");
}

// Event or ticket registration without credentials is still a commerce submission.
$paid = $transform('<form><label>Name</label><input id="n"><label>Seats</label><select id="s"><option>1</option><option>2</option></select><button type="submit">Register</button></form>');
$assert($rawForm($paid), 'registration without a password stays preserved as a commerce submission');
$pay = $transform('<form><label>Name</label><input id="n"><label>Password</label><input type="password" id="p"><label>Plan</label><select id="g"><option>A</option></select><button type="submit">Pay</button></form>');
$assert($rawForm($pay), 'a password form that pays stays preserved');

if ( $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "Account registration form not commerce: passed\n";
