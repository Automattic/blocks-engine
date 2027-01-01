<?php
declare(strict_types=1);

/** Which forms of a kept design WordPress receives, and what the page then says about them. */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\OriginalHtml\OriginalHtmlSite;

$check = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$compile = static fn(string $main, string $script = '', bool $connected = true, string $lang = 'en'): array => (new OriginalHtmlSite())->compile(
    array('index.html' => '<!doctype html><html lang="' . $lang . '"><body><main>' . $main . '</main><script>' . $script . '</script></body></html>'),
    array('asset_base' => '/a/', 'forms_connected' => $connected)
);
$codes = static fn(array $site): array => array_column($site['diagnostics'], 'reason', 'code') + array_fill_keys(array_column($site['diagnostics'], 'code'), null);
$radios = '<input type="radio" name="one" value="a"><input type="radio" name="one" value="b"><input type="radio" name="two" value="c">';

// Sent: it asks how to answer, asks for a name and has room to write, or goes to a mail address. What its words say does not matter.
$ask = '<input name="who" autocomplete="name"><textarea name="words"></textarea>';
foreach (array('Send me a copy', 'Find a time', 'Get answers', 'Request a sample bag', 'Join & save 10%', 'Get results by email', '送信', 'カートに追加') as $button) {
    $said = ' ' . $button;
    $check(1 === ($compile('<form><input name="n"><input type="email" name="e"><button>' . $button . '</button></form>')['counts']['form'] ?? 0), 'Sent, as it asks for an email address:' . $said);
    $check('unclear' === ($codes($compile('<h2>Contact us</h2><form>' . $radios . '<textarea name="words"></textarea><button>' . $button . '</button></form>'))['original_html_form_left_alone'] ?? null), 'Left alone, as nothing shows that it is a message:' . $said);
}
foreach (array(
    'a name and room to write' => array('<form id="f">' . $ask . '<button>OK</button></form>', ''),
    'a mail address' => array('<form id="f" action="mailto:a@example.com">' . $radios . '<button>OK</button></form>', ''),
    'a script that writes an email' => array('<form id="f">' . $radios . '<button>OK</button></form>', 'f.onsubmit = e => { e.preventDefault(); link.href = "mailto:a@example.com?body=" + text }'),
) as $name => list($markup, $script)) {
    $site = $compile($markup, $script);
    $check(1 === ($site['counts']['form'] ?? 0) && array_key_exists('original_html_form_without_reply', $codes($site)), 'Sent, without a reply: ' . $name . ' ' . json_encode($site['diagnostics']));
}
$site = $compile('<form><input name="n" autocomplete="name"><input type="email" name="e"><button>Send</button></form>');
$check(array() === $site['diagnostics'] && 1 === $site['counts']['form'], 'A form that asks for an email address needs no remark.');
$check(!str_contains($site['pages'][0]['content'], 'data-sent'), 'The theme thanks in English.');
// What a script does counts just as much when another script loads it.
$filled = '<form id="f"><input name="n" autocomplete="name"><input type="email" name="e"><input type="hidden" name="slot"><button>Send</button></form>';
$script = 'document.querySelector("#f").addEventListener("submit", e => { e.target.elements.slot.value = total })';
$loaded = (new OriginalHtmlSite())->compile(
    array('index.html' => '<!doctype html><html lang="en"><body><main>' . $filled . '</main><script type="module" src="js/app.js"></script></body></html>', 'js/app.js' => 'import "./parts/ask.js"', 'js/parts/ask.js' => 'import { a } from "../last.js"', 'js/last.js' => $script, 'js/unused.js' => 'fetch("/x")'),
    array('asset_base' => '/a/', 'forms_connected' => true)
);
$check(array() !== $loaded['diagnostics'] && $loaded['diagnostics'] === $compile($filled, $script)['diagnostics'], 'A script loaded by a script is read: ' . json_encode($loaded['diagnostics']));
// Only the engine's own marks reach the host.
$content = $compile('<form DATA-SEND="wordpress" data-send-step="review" data-send-label="Pay" data-sender="x"><input type="email" name="e"><button>Send</button></form>')['pages'][0]['content'];
$check(preg_match('~<form DATA-SEND|data-send-(?:step|label)~', $content) === 0 && str_contains($content, 'data-source-send-step="review" data-source-send-label="Pay" data-sender="x"') && 1 === substr_count($content, ' data-send="wordpress"'), 'Marks a source wrote get another name: ' . $content);
$thanked = '<form data-sent="Mine"><input name="n" autocomplete="name"><input type="email" name="e"><button>Send</button></form>';
foreach (array('es' => 'Gracias. Su mensaje se ha enviado.', 'de-CH' => 'Danke. Ihre Nachricht wurde gesendet.', 'fr' => 'Merci. Votre message a été envoyé.') as $lang => $words) {
    $content = $compile($thanked, '', true, $lang)['pages'][0]['content'];
    $check(1 === substr_count($content, ' data-sent="' . $words . '"') && str_contains($content, 'data-source-sent="Mine"'), 'Thanks in the language of the page, and not in words the source gave itself: ' . $content);
}
$check(!str_contains($compile($thanked, '', true, 'ja')['pages'][0]['content'], ' data-sent='), 'A language it does not know gets the words of the theme.');

// Left alone, and why.
$two = '<input name="a"><textarea name="b"></textarea>';
$mail = '<input name="n" autocomplete="name"><input type="email" name="e">';
$keeps = 'function keep(d) { localStorage.setItem("d", d) } document.getElementById("f").onsubmit = send; function send(e) { keep(1) }';
foreach (array(
    'a product' => array('<form>' . $radios . '<button>Dodaj do koszyka</button></form>', '', 'unclear'),
    'a name without room to write' => array('<form><input name="n" autocomplete="name"><input name="size"><button>Send</button></form>', '', 'unclear'),
    'room to write without a name' => array('<form id="f">' . $two . '<button>Send</button></form>', '', 'unclear'),
    'a list the visitor keeps' => array('<form id="f">' . $mail . '<button>Book it</button></form>', $keeps, 'kept_in_browser'),
    'a script that passes it on' => array('<form id="f">' . $mail . '<button>Send</button></form>', '$("#f").on("submit", function () { window.open("https://chat.example/?t=1") })', 'own_script'),
    'a script that passes it on without naming the protocol' => array('<form id="f">' . $mail . '<button>Send</button></form>', '$("#f").on("submit", function () { window.open("//chat.example/?t=1") })', 'own_script'),
) as $name => list($markup, $script, $reason)) {
    $site = $compile($markup . '<p>Demo form. Nothing is sent.</p>', $script);
    $row = array_column($site['diagnostics'], null, 'code')['original_html_form_left_alone'] ?? array();
    $check(!str_contains($site['pages'][0]['content'], 'data-send') && $reason === ($row['reason'] ?? null), 'Left alone: ' . $name . ' ' . json_encode($site['diagnostics']));
    $check('index.html' === $row['source_path'] && '' !== $row['selector'] && '' !== $row['excerpt'] && str_contains($row['advice'], 'data-send="wordpress"') && 1 === count($site['diagnostics']), 'The report says where it is and what can be done: ' . json_encode($row));
}
// A card is never asked for by mail, also when its field does not say that it is one.
$check(!str_contains($compile('<form>' . $mail . '<button>Send</button><button formaction="//elsewhere.example/x">Elsewhere</button></form>')['pages'][0]['content'], 'data-send'), 'A button that sends it to another site.');
foreach (array('name="cardNumber"', 'id="cc-num"', 'name="card_exp"', 'name="cvv"', 'name="pay[cvc]"', 'name="a" placeholder="1234 5678 9012 3456"', 'name="a" placeholder="•••• •••• •••• ••••"', 'type="hidden" name="card_number"', 'readonly autocomplete="cc-number"') as $field) {
    $check(!str_contains($compile('<form>' . $mail . '<input ' . $field . '><button>OK</button></form>')['pages'][0]['content'], 'data-send'), 'A card: ' . $field);
}
$row = array_column($compile('<form id="pay"><input name="u"><input type="password" name="p"><button>OK</button></form>')['diagnostics'], null, 'code')['original_html_form_left_alone'] ?? array();
$check('private' === ($row['reason'] ?? null) && 'form#pay' === $row['selector'] && '' !== $row['advice'], 'A form with a password or card is in the report: ' . json_encode($row));
foreach (array('name="card-note"', 'name="cardinal"', 'name="discard"', 'name="a" placeholder="604 555 0100"') as $field) $check(1 === ($compile('<form>' . $mail . '<input ' . $field . '><button>OK</button></form>')['counts']['form'] ?? 0), 'No card: ' . $field);
// A field without a name counts: the theme gives it one. A field nobody could receive keeps the form with the design.
$site = $compile('<form><input type="email" name="e"><textarea placeholder="Your message"></textarea><button>Send</button></form>');
$check(1 === ($site['counts']['form'] ?? 0), 'Sent with a field that has no name.');
$site = $compile('<form><input placeholder="Name" autocomplete="name"><textarea></textarea><button>Send</button></form>');
$check(1 === ($site['counts']['form'] ?? 0), 'Sent when no field has a name: ' . json_encode($site['diagnostics']));
foreach (array(
    'words typed in a part of the page' => '<form>' . $mail . '<div contenteditable="true"></div><button>Send</button></form>',
    'a choice made of buttons' => '<form>' . $mail . '<button type="button" aria-pressed="false">Large</button><button>Send</button></form>',
    'a role that says it is a field' => '<form>' . $mail . '<span role="slider" tabindex="0"></span><button>Send</button></form>',
    'a field that stands outside it' => '<form id="f">' . $mail . '<button>Send</button></form><textarea form="f" name="m"></textarea>',
) as $name => $markup) {
    $site = $compile($markup);
    $check(!str_contains($site['pages'][0]['content'], 'data-send') && 'field_not_received' === ($codes($site)['original_html_form_left_alone'] ?? null), 'Left alone, or an answer would be lost: ' . $name . ' ' . json_encode($site['diagnostics']));
}
// So does a script that puts something in a field at the moment of sending, when the form has a hidden field. Which field it means is not looked at.
$slot = '<form id="f">' . $mail . '<input type="hidden" name="slot"><button id="go" class="go">Send</button></form>';
foreach (array(
    'a hidden field' => 'f.addEventListener("submit", () => { f.slot.value = chosen.join() })',
    'a hidden field it looked up' => 'const s = document.querySelector("[name=x], #f input"); const t = document.getElementById("slot"); f.onsubmit = () => { t.value = pick }',
    'a field it makes' => 'f.onsubmit = () => { const more = document.createElement("input"); more.name = "guests"; f.append(more) }',
    'through a variable' => 'const p = look("slot"); f.onsubmit = () => { p.value = pick }',
    'adding to it' => 'f.onsubmit = () => { f.slot.value += "," + pick }',
    'with jQuery' => '$("#f").on("submit", function () { $("#slot").val(pick) })',
    'as an attribute' => 'f.onsubmit = () => { s.setAttribute("value", pick) }',
    'in some field' => 'f.onsubmit = () => { copy.value = text }',
    'on a click of the button' => 'document.querySelector("#go").addEventListener("click", () => { f.elements.slot.value = 1 })',
) as $name => $script) {
    $site = $compile(str_replace('name="slot"', 'name="slot" id="slot"', $slot), $script);
    $check('field_not_received' === ($codes($site)['original_html_form_left_alone'] ?? null), 'Left alone, or an answer would be lost: ' . $name . ' ' . json_encode($site['diagnostics']));
}
foreach (array(
    'a field filled in before' => 'day.onclick = () => { f.slot.value = "Mon" }; f.onsubmit = e => { e.preventDefault() }',
    'a field it empties' => 'f.onsubmit = () => { f.slot.value = ""; f.reset() }',
    'a value it only reads' => 'f.onsubmit = () => { if (f.slot.value === "" || $(f.slot).val() == "") warn() }',
) as $name => $script) $check(1 === ($compile($slot, $script)['counts']['form'] ?? 0), 'Sent: ' . $name);
$check(1 === ($compile('<form id="f">' . $mail . '<button>Send</button></form>', 'f.onsubmit = () => { copy.value = text }')['counts']['form'] ?? 0), 'Sent: without a hidden field nothing is lost.');
$check('field_not_received' === ($codes($compile('<form id="f">' . $mail . '<textarea name="body" hidden></textarea><button>Send</button></form>', 'f.onsubmit = () => { body.value = editor.html() }'))['original_html_form_left_alone'] ?? null), 'A hidden field for more words counts too.');
// A click on the button that sends the form is part of the form's own script.
$site = $compile($slot, 'const b = document.querySelector(".go"); b.addEventListener("click", e => { e.preventDefault(); fetch("https://mail.example/") })');
$check('own_script' === ($codes($site)['original_html_form_left_alone'] ?? null), 'A click that passes it on: ' . json_encode($site['diagnostics']));
$site = $compile($slot . '<button id="top">Up</button>', 'document.querySelector("#top").addEventListener("click", () => { fetch("https://mail.example/") })');
$check(1 === ($site['counts']['form'] ?? 0), 'The click on another button says nothing.');

// The server the design's script or form expected does not come with the files.
foreach (array(
    'its script' => array('<form id="f">' . $mail . '<button>Send</button></form>', 'document.getElementById("f").onsubmit = async e => { await fetch("/api/subscribe", { method: "POST" }) }'),
    'its address' => array('<form method="post" action="/subscribe.php">' . $mail . '<button>Send</button></form>', ''),
) as $name => list($markup, $script)) {
    $site = $compile($markup, $script);
    $check(1 === ($site['counts']['form'] ?? 0) && array_key_exists('original_html_form_server_missing', $codes($site)), 'The report says the design expected a server of its own: ' . $name . ' ' . json_encode($site['diagnostics']));
}
$check(!array_key_exists('original_html_form_server_missing', $codes($compile('<form action="#thanks">' . $mail . '<button>Send</button></form>'))), 'A place on the page is no server.');

// The script of another form says nothing about this one.
$site = $compile('<section><form id="ask">' . $mail . '<button>Send</button></form></section><section><form id="list">' . $two . '<button>Save</button></form></section>', 'document.getElementById("list").addEventListener("submit", () => { localStorage.setItem("a", 1) })');
$check(1 === substr_count($site['pages'][0]['content'], 'data-send='), 'Only the message is sent.');

// Words near a form that now sends stay as they are, and are reported word for word.
$near = static fn(array $site): ?array => array_column($site['diagnostics'], 'texts', 'code')['original_html_form_notice_to_check'] ?? null;
$form = '<form id="ask"><h3>Ask us</h3><label>Email <input type="email" name="e"></label><textarea name="m"></textarea><button>Send</button>';
foreach (array(
    'Nothing is sent.', 'Nothing is stored.', 'Demo only — no data is stored.', 'This form does not collect any data.', 'We do not store your data.', 'Do not submit this form.', 'On-demand pricing',
    'Do not send any order details here.', 'Do not submit your booking form here.', 'Never send information here.', 'This site does not send email.', 'Request a demo.', 'Demo-Formular', 'Solicitud de prueba', 'Draft messages are saved here.', '送信されません。',
) as $text) {
    foreach (array('<small>' . $text . '</small></form>', '</form><p>' . $text . '</p>') as $markup) {
        $site = $compile('<section>' . $form . $markup . '</section>');
        $check(str_contains($site['pages'][0]['content'], $text) && array($text) === $near($site), 'Stays and is reported: ' . $text . ' ' . json_encode($near($site)));
    }
}
$site = $compile('<section><p>One.</p><p>Two.</p><p>Three.</p>' . $form . '</form></section><section><p>Nothing is <b>sent</b>, <a href="/x">why?</a></p><p>Five.</p><p>Six.</p></section>');
$check(array('Two.', 'Three.', 'Nothing is sent, why?', 'Five.') === $near($site), 'Only the nearest, each of them whole: ' . json_encode($near($site)));
$site = $compile('<div>' . $form . '</form><p>Mine.</p></div><div><form>' . $radios . '<button>Play</button></form><p>Nothing is sent.</p></div>');
$check(array('Mine.') === $near($site), 'Not the words of another form: ' . json_encode($near($site)));
$check(null === $near($compile('<section>' . $form . '</form><p>Nothing is sent.</p></section>', '', false)), 'Without someone to receive them the words are still true.');

// A design that first shows the message: it is sent from there, and only then.
$part = '<div id="look" hidden><p>Not sent yet.</p><button type="button">Copy</button></div>';
$ask = '<form id="ask">' . $mail . '<textarea name="m"></textarea><button>Review</button></form>';
$steps = array(
    'a part shown' => 'const box = document.querySelector("#look"); ask.addEventListener("submit", e => { e.preventDefault(); box.hidden = false })',
    'found by a helper' => 'const $ = s => document.querySelector(s); $("#ask").onsubmit = e => { $("#look").removeAttribute("hidden") }',
    'shown by a function' => 'function show() { document.getElementById("look").classList.add("on") } ask.addEventListener("submit", e => { show() })',
);
foreach ($steps as $name => $script) {
    $site = $compile($ask . $part, $script);
    $check(str_contains($site['pages'][0]['content'], 'data-send="wordpress" data-send-step="review">') && array_key_exists('original_html_form_sent_from_review', $codes($site)), 'Sent from the review: ' . $name . ' ' . json_encode($site['diagnostics']));
}
$site = $compile($ask . $part, $steps['a part shown'], true, 'nl');
$check(str_contains($site['pages'][0]['content'], 'data-send-step="review" data-send-label="Bericht versturen"'), 'The button speaks the language of the page.');
$site = $compile(str_replace('<button>', '<button id="go">', $ask) . $part, 'document.getElementById("go").onclick = e => { e.preventDefault(); document.querySelector("#look").hidden = false }');
$check(str_contains($site['pages'][0]['content'], 'data-send="wordpress">') && array_key_exists('original_html_form_own_ending_left_out', $codes($site)), 'A review that opens by a click on the button never hears of the sending, so the message goes at once: ' . json_encode($site['diagnostics']));
foreach (array(
    'only words' => array(str_replace('<button type="button">Copy</button>', '<a href="mailto:a@example.com">a@example.com</a> also works.', $part), $steps['a part shown'], true),
    'the mail app' => array($part, 'ask.onsubmit = e => { location.href = "mailto:a@example.com"; look.hidden = false }', false),
    'an error' => array(str_replace('id="look"', 'id="look" role="alert"', $part), $steps['a part shown'], false),
    'a part shown at another time' => array($part, 'open.onclick = () => { look.hidden = false }; ask.onsubmit = e => { e.preventDefault() }', false),
    'nothing' => array($part, '', false),
) as $name => list($html, $script, $isEnding)) {
    $site = $compile($ask . $html, $script);
    $check(str_contains($site['pages'][0]['content'], 'data-send="wordpress"' . ('the mail app' === $name ? ' data-send-else="mail">' : '>')) && !str_contains($site['pages'][0]['content'], 'data-send-step') && $isEnding === array_key_exists('original_html_form_own_ending_left_out', $codes($site)), 'Sent at once: ' . $name . ' ' . json_encode($site['diagnostics']));
}
// Only a script that itself goes to a mail address can be left to open the mail app. Otherwise it may thank for a message nobody got.
$mailto = '<form id="ask" action="mailto:a@example.com">' . $mail . '<button>Send</button></form><p id="thanks"></p>';
foreach (array(
    'its own address' => array('ask.onsubmit = e => { e.preventDefault(); location.href = "mailto:a@example.com?body=" + text }', true),
    'the address of the form' => array('ask.onsubmit = e => { e.preventDefault(); window.location.assign(e.target.getAttribute("action") + "?body=" + text) }', true),
    'its property' => array('ask.onsubmit = e => { e.preventDefault(); location = ask.action + "?body=" + text }', true),
    'no script' => array('', false),
    'a thank-you' => array('ask.onsubmit = e => { e.preventDefault(); thanks.textContent = "Your message was sent"; location.href = "#thanks" }', false),
    'a mail address only in words' => array('ask.onsubmit = e => { e.preventDefault(); thanks.textContent = "Or use mailto:a@example.com"; location.href = "#thanks" }', false),
    'an address that cannot be told' => array('ask.onsubmit = e => { e.preventDefault(); const to = "mailto:a@example.com"; location.href = to }', false),
) as $name => list($script, $opens)) {
    $content = $compile($mailto, $script)['pages'][0]['content'];
    $check(str_contains($content, 'action="mailto:a@example.com" data-send="wordpress"') && $opens === str_contains($content, 'data-send-else="mail"'), 'Left to the mail app: ' . $name . ' ' . $content);
}
$check(array('Not sent yet.') === $near($compile($ask . $part, $steps['a part shown'])), 'The words of the review count as near.');

echo "Original HTML forms contract passed.\n";
