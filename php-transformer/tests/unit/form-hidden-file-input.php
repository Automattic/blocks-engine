<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$capturedHidden = ' data-blocks-engine-capture-native-control-state=\'{"version":1,"kind":"file","rendered":false}\'';
$html = '<main><form method="post"><label for="message">Message</label><input id="message" name="message">'
    . '<label for="attachments">Choose files</label><input id="attachments" type="file" name="attachments" multiple accept=".pdf,image/*" style="display:none"' . $capturedHidden . '>'
    . '<div><div><label for="photo"><svg aria-hidden="true"><title>Plus</title></svg></label><!-- icon --><label for="photo">Choose a photo</label></div><input type="file" id="photo" name="photo" hidden' . $capturedHidden . '> </div>'
    . '<div><label for="proof"><span aria-hidden="true">+</span></label><label for="proof">Add proof</label>'
    . '<input type="file" id="proof" name="proof"' . $capturedHidden . '><p>Use a clear scan</p></div>'
    . '<div><button type="button">Back</button><input type="file" name="nav-decoy" hidden' . $capturedHidden . '><button type="button">Next</button></div>'
    . '<div><input type="file" name="send-decoy" hidden' . $capturedHidden . '><button type="button">Send</button></div>'
    . '<div><input type="file" name="decoy" hidden' . $capturedHidden . '><span role="button">Choose</span><input type="file" name="ambiguous" hidden' . $capturedHidden . '></div>'
    . '<input type="file" name="unused" style="display:none"' . $capturedHidden . '>'
    . '<input type="file" name="trap" tabindex="-1" aria-hidden="true" style="display:none"' . $capturedHidden . '>'
    . '<button type="submit">Send</button></form></main>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
$declaration = current(array_filter($result['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn (array $d): bool => 'forms' === ($d['type'] ?? null)));
$files = array_filter($declaration['payload']['entities'][0]['controls'] ?? array(), static fn (array $control): bool => 'file' === ($control['type'] ?? null));
$byName = array_column($files, null, 'name');
if ( array('attachments', 'photo', 'proof') !== array_keys($byName) ) {
    throw new RuntimeException('Only the file pickers with active triggers reach the form contract.');
}
if ( isset($byName['attachments']['hidden']) || isset($byName['photo']['hidden'])
    || true !== ($byName['attachments']['multiple'] ?? null) || '.pdf,image/*' !== ($byName['attachments']['accept'] ?? null) ) {
    throw new RuntimeException('File pickers reach the provider without hidden suppression and retain authored upload constraints.');
}

if ( 'Choose a photo' !== ($byName['photo']['label'] ?? null) || 'Add proof' !== ($byName['proof']['label'] ?? null) ) {
    throw new RuntimeException('An icon-only trigger must not hide the file picker caption.');
}

$blocks = $result['source_reports']['wordpress_site_plan']['quality']['fallbacks'][0]['readable_blocks'] ?? array();
$readable = json_encode($blocks, JSON_THROW_ON_ERROR);
if ( ! str_contains($readable, 'Use a clear scan') || str_contains($readable, 'authored-label') ) {
    throw new RuntimeException('Upload labels must travel with their field rather than survive as standalone controls.');
}

$wizard = '<main><form><section><input name="name"><button type="button">Next</button></section>'
    . '<section hidden><label for="scan">Scan</label><input id="scan" name="scan" type="file" style="display:none">'
    . '<input name="decoy" type="file" style="display:none"><button type="submit">Send</button></section></form></main>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $wizard)))->toArray();
$controls = array_column($result['fallbacks'][0]['controls'] ?? array(), null, 'name');
if ( false !== ($controls['scan']['workflow_step']['rendered'] ?? null) || isset($controls['scan']['hidden'])
    || 'none' !== ($controls['decoy']['hidden']['value'] ?? null) ) {
    throw new RuntimeException('Only an operable picker may ignore its own hiding inside a later form step.');
}

$help = '<main><form><input name="name"><div><div><label for="resume">Document</label><span>PDF only</span></div>'
    . '<input type="file" id="resume" hidden' . $capturedHidden . '></div><button type="submit">Send</button></form></main>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $help)))->toArray();
$blocks = $result['source_reports']['wordpress_site_plan']['quality']['fallbacks'][0]['readable_blocks'] ?? array();
if ( ! str_contains(json_encode($blocks, JSON_THROW_ON_ERROR), 'PDF only') ) {
    throw new RuntimeException('A picker label wrapper must retain its separate instructions.');
}

$inactive = '<main><form><input name="name">'
    . '<div><label for="inactive" hidden>Inactive</label><input type="file" name="inactive" id="inactive" hidden' . $capturedHidden . '></div>'
    . '<label for="wrapped">Wrapped</label><div style="display:none"><input type="file" name="wrapped" id="wrapped" hidden' . $capturedHidden . '></div>'
    . '<button type="submit">Send</button></form></main>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $inactive)))->toArray();
$controls = array_column($result['fallbacks'][0]['controls'] ?? array(), 'name');
if ( ! in_array('name', $controls, true) || array_intersect(array('inactive', 'wrapped'), $controls) ) {
    throw new RuntimeException('Both the label and the picker wrapper must be visible.');
}
