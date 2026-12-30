<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// A converted login form keeps its author's look on the markup WordPress prints.
$chrome = HeadlessChrome::resolve();
if ( '' === $chrome ) {
    echo HeadlessChrome::MISSING . "\n";
    exit(0);
}

// wp_login_form(), as core/loginout renders it in a block theme.
$wordpress = '<div class="logged-out has-login-form wp-block-loginout"><form name="loginform" id="loginform" action="/wp-login.php" method="post">'
    . '<p class="login-username"><label for="user_login">Username or Email Address</label> <input type="text" name="log" id="user_login" autocomplete="username" class="input" value="" size="20"></p>'
    . '<p class="login-password"><label for="user_pass">Password</label> <input type="password" name="pwd" id="user_pass" autocomplete="current-password" class="input" value="" size="20"></p>'
    . '<p class="login-remember"><label><input name="rememberme" type="checkbox" id="rememberme" value="forever"> Remember Me</label></p>'
    . '<p class="login-submit"><input type="submit" name="wp-submit" id="wp-submit" class="button button-primary wp-block-button__link wp-element-button" value="Log In"> <input type="hidden" name="redirect_to" value="/"></p>'
    . '</form></div>';
// Core's block styles and a block theme's button element.
$core = '.wp-block-loginout{box-sizing:border-box}:where(.wp-block-button__link){box-shadow:none;text-decoration:none;border-radius:9999px;padding:calc(.667em + 2px) calc(1.333em + 2px)}'
    . '.wp-block-button__link{cursor:pointer;display:inline-block;text-align:center;word-break:break-word;box-sizing:border-box;height:100%;align-content:center}'
    . ':root :where(.wp-element-button,.wp-block-button__link){background-color:#32373c;border-width:0;color:#fff;font-family:inherit;font-size:inherit;letter-spacing:1px;line-height:inherit;padding:calc(.667em + 2px) calc(1.333em + 2px);text-decoration:none;text-transform:uppercase}';

$reset = '*{box-sizing:border-box}body{margin:0;font:16px/1.5 Arial}button,input{font:inherit}';
$forms = array(
    // Tag selectors below the card; the fields sit inside their labels.
    'tag selectors' => array(
        $reset . '.panel{width:320px;padding:24px;border:1px solid #ccd;border-radius:16px;background:#fff;box-shadow:0 2px 9px #0003}'
        . '.panel label{display:block;margin-top:12px;font-size:14px;font-weight:700}.panel input{width:100%;min-height:45px;margin-top:7px;padding:10px 12px;border:1px solid #d9dce3;border-radius:9px;background:#fff}'
        . '.panel input:focus{border-color:#8291ed}.panel button:hover{background:#139}.panel button{width:100%;min-height:44px;margin-top:16px;border:0;border-radius:99px;background:#24c;color:#fff;font-weight:700}@media(max-width:5000px){.panel button{background:#137}}'
        . '.modes{display:flex}.panel .quiet{width:auto;margin-top:0;background:#fff;color:#456;font-size:14px}',
        '<form class="panel"><div class="modes"><button type="button" class="quiet">Create an account</button></div><label data-part="identity-label">Email<input data-part="identity" type="email" name="email"></label>'
        . '<label data-part="password-label">Password<input data-part="password" type="password" name="password"></label><button data-part="submit">Log in</button></form>',
        array( 'link' => '.quiet' ),
    ),
    // A class on every part; each field has a wrapper and a separate label.
    'classed controls' => array(
        $reset . '.box{width:360px;padding:30px;border:2px solid #345;background:#f4f1ea}.row{margin-bottom:20px}.caption{display:block;margin-bottom:4px;color:#345;font-size:13px;letter-spacing:.5px}'
        . '.field{display:block;width:100%;height:40px;padding:0 10px;border:0;border-bottom:2px solid #345;background:#ffe9b0;color:#123}.field:focus{border-bottom-color:#c30}'
        . '.check{width:20px;height:20px;margin:0 8px 0 0}.check-label{display:flex;align-items:center;color:#567;font-size:14px}.send{height:42px;padding:0 28px;border:2px solid #345;border-radius:4px;background:transparent;color:#345}',
        '<form class="box"><div class="row"><label class="caption" for="u" data-part="identity-label">User</label><input class="field" id="u" name="username" data-part="identity"></div>'
        . '<div class="row"><label class="caption" for="p" data-part="password-label">Password</label><input class="field" id="p" type="password" name="password" data-part="password"></div>'
        . '<div class="row"><label class="check-label" data-part="remember-label"><input class="check" type="checkbox" name="remember" data-part="remember">Remember me</label></div>'
        . '<input type="submit" class="send" value="Log in" data-part="submit"></form>',
        array(),
    ),
    // A registration form keeps its box, and the submit's look on the link too.
    'registration' => array(
        $reset . '.join{display:flex;flex-direction:column;gap:14px;width:300px;padding:20px;border:1px solid #999;border-radius:6px}.join label{font-weight:700}.join input{padding:8px;border:1px solid #777;border-radius:3px}'
        . '.join button{padding:10px 20px;border:0;border-radius:5px;background:#063;color:#fff;font-size:15px}',
        '<form class="join"><label for="m" data-part="identity-label">Email</label><input id="m" type="email" name="email" data-part="identity"><label for="s" data-part="password-label">Password</label><input id="s" type="password" name="password" data-part="password"><button data-part="submit">Create account</button></form>',
        array( 'link' => '[data-part=submit]' ),
    ),
);

$text = array( 'color', 'font-size', 'font-weight', 'letter-spacing', 'text-transform' );
$box = array( 'background-color', 'border-top-width', 'border-top-color', 'border-bottom-width', 'border-bottom-color', 'border-top-left-radius', 'padding-top', 'padding-left' );
$control = array( ...$text, ...$box, 'width', 'height' );
$properties = array(
    'card' => array( ...$box, 'box-shadow', 'width' ),
    'identity-label' => $text,
    'password-label' => $text,
    'remember-label' => $text,
    'identity' => $control,
    'password' => $control,
    'identity:focus' => array( 'border-top-color', 'border-bottom-color' ),
    'remember' => array( 'width', 'height', 'background-color', 'margin-right' ),
    // The label a submit carries, and so its automatic width, is WordPress's.
    'submit' => array_diff($control, array( 'width' )),
    // Letter spacing and case the author left unset are the theme's on every converted button.
    'link' => array_diff($control, array( 'width', 'letter-spacing', 'text-transform' )),
    // The distance between the two fields.
    'rhythm' => array( 'gap' ),
);

$measure = static function (string $page, array $selectors) use ($chrome, $properties): array {
    $file = tempnam(sys_get_temp_dir(), 'login-look-') . '.html';
    // A headless page is not always the focused one: a class of the same weight stands in for the state.
    $page = str_replace(':focus', '.focused', $page);
    file_put_contents($file, $page . '<script>onload=()=>{const selectors=' . json_encode($selectors) . ',properties=' . json_encode(array_map('array_values', $properties)) . ',out={};'
        . 'const read=(part,element)=>{const style=getComputedStyle(element);out[part]=Object.fromEntries(properties[part].map(name=>[name,style.getPropertyValue(name)]))};'
        . 'const part=name=>document.querySelector(selectors[name]);'
        . 'for(const name in selectors)if(part(name))read(name,part(name));'
        . 'out.rhythm={gap:Math.round(part("password").getBoundingClientRect().top-part("identity").getBoundingClientRect().bottom)};'
        . 'part("identity").classList.add("focused");read("identity:focus",part("identity"));'
        . 'const result=document.createElement("pre");result.id="measurement";result.textContent=JSON.stringify(out);document.body.append(result)}</script>');
    try {
        $output = (string) shell_exec(HeadlessChrome::command($chrome) . ' --virtual-time-budget=2000 --dump-dom ' . escapeshellarg('file://' . $file) . ' 2>/dev/null');
    } finally {
        unlink($file);
    }
    if ( ! preg_match('/<pre id="measurement">(.*?)<\/pre>/s', $output, $match) ) {
        throw new RuntimeException('Browser did not report styles.');
    }
    return json_decode(html_entity_decode($match[1]), true, 512, JSON_THROW_ON_ERROR);
};

$failures = 0;
foreach ( $forms as $name => [ $css, $form, $extra ] ) {
    $page = static fn (string $head, string $body): string => '<!doctype html><html><head><title>Members</title>' . $head . '</head><body><main><h1>Members</h1>' . $body . '</main></body></html>';
    $link = '<link rel="stylesheet" href="style.css">';
    // A page without the form shares its stylesheet, and must not send it rules of its own.
    $plan = ( new WordPressSitePlan() )->fromCompilerResult(( new ArtifactCompiler() )->compile(array( 'entrypoint' => 'index.html', 'files' => array(
        'index.html' => $page($link, '<div class="notice"><p>Welcome to the members area.</p><p>Bring a friend.</p></div>'),
        'login.html' => $page($link, str_replace(' data-part', ' data-unused', $form)),
        'style.css' => $css . '.notice{padding:20px;background:#fff}',
    ) ))->toArray());
    $login = array_column($plan['pages'], null, 'source_path')['login.html'];
    // The presets WordPress prints from the theme's theme.json.
    $styles = '';
    $tokens = $plan['theme']['design_system'];
    foreach ( array( array( 'color', $tokens['palette'], 'color' ), array( 'font-size', $tokens['font_sizes'], 'size' ), array( 'spacing', $tokens['spacing'], 'size' ) ) as [ $preset, $entries, $key ] ) {
        foreach ( $entries as $entry ) {
            $styles .= ":root{--wp--preset--{$preset}--{$entry['slug']}:{$entry[$key]}}";
        }
    }
    foreach ( $tokens['palette'] as [ 'slug' => $slug ] ) {
        $styles .= ".has-{$slug}-color{color:var(--wp--preset--color--{$slug})!important}.has-{$slug}-background-color{background-color:var(--wp--preset--color--{$slug})!important}";
    }
    foreach ( $plan['assets'] as $asset ) {
        $delivered = array_filter($asset['scopes'] ?? array(), static fn (array $scope): bool => 'global' === $scope['kind'] || 'login.html' === ($scope['source_path'] ?? ''));
        if ( 'css' === $asset['kind'] && array() !== $delivered ) {
            $styles .= $asset['content'] . "\n";
        }
    }
    $markup = str_replace('<!-- wp:loginout {"displayLoginAsForm":true} /-->', $wordpress, $login['canonical_block_markup'], $rendered);
    if ( 1 !== $rendered || str_contains($markup, 'wp:html') ) {
        throw new RuntimeException("{$name}: expected one native login form.");
    }

    $expected = $measure($page('<style>' . $css . '</style>', $form), array( 'card' => 'form', ...$extra ) + array_combine(
        $parts = array( 'identity-label', 'password-label', 'remember-label', 'identity', 'password', 'remember', 'submit' ),
        array_map(static fn (string $part): string => "[data-part={$part}]", $parts)
    ));
    $actual = $measure('<!doctype html><html class="' . $login['document_metadata']['root_attributes']['class'] . '"><style>' . $core . '</style><style>' . $styles . '</style><body>' . $markup, array(
        'card' => '.wp-block-group:has(> .wp-block-loginout)',
        'identity-label' => '.login-username label',
        'password-label' => '.login-password label',
        'remember-label' => '.login-remember label',
        'identity' => '#user_login',
        'password' => '#user_pass',
        'remember' => '#rememberme',
        'submit' => '#wp-submit',
        'link' => '.wp-block-button a[href*="action=register"]',
    ));
    // A page's other blocks keep their native colour next to the form's state rules.
    if ( ! str_contains(array_column($plan['pages'], null, 'source_path')['index.html']['canonical_block_markup'], '"backgroundColor":"') ) {
        ++$failures;
        fwrite(STDERR, "FAIL: {$name}: another page's block lost its background preset\n");
    }
    if ( ! isset($expected['remember']) && ( '13px' !== $actual['remember']['width'] ) ) {
        ++$failures;
        fwrite(STDERR, "FAIL: {$name}: a rule for other controls reached WordPress's checkbox: " . json_encode($actual['remember']) . "\n");
    }
    foreach ( $expected as $part => $style ) {
        $difference = array_diff_assoc($style, $actual[$part] ?? array());
        if ( array() !== $difference ) {
            ++$failures;
            fwrite(STDERR, "FAIL: {$name}: {$part} expected " . json_encode($difference) . ', got ' . json_encode(array_intersect_key($actual[$part] ?? array(), $difference)) . "\n");
        }
    }
}
if ( 0 < $failures ) {
    exit(1);
}
echo "Login form author look passed\n";
