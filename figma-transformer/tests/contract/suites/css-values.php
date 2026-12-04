<?php

declare(strict_types=1);

$render = static function (string $family, array $fields = array(), array $options = array()): array {
    $makeText = static fn (string $id, string $name, array $style): array => array(
        'id' => $id,
        'type' => 'TEXT',
        'name' => $name,
        'characters' => 'Sample text',
        'fontSize' => 18,
        'style' => $style,
    );
    $body = $makeText('css:body', 'Body', array('fontFamily' => 'Fixture Sans'));
    $body['styledTextSegments'] = array(
        array('characters' => 'Sample ', 'style' => array('fontFamily' => $family)),
        array('characters' => 'text', 'style' => array('fontWeight' => 700)),
    );
    $desktop = array(
        'id' => 'css:desktop', 'type' => 'FRAME', 'name' => 'Desktop', 'width' => 1440, 'height' => 600,
        'children' => array($body + $fields),
    );
    $mobile = array(
        'id' => 'css:mobile', 'type' => 'FRAME', 'name' => 'Mobile', 'width' => 390, 'height' => 600,
        'children' => array($makeText('css:body-mobile', 'Body', array('fontFamily' => $family)) + $fields),
    );
    $guide = array(
        'id' => 'css:guide', 'type' => 'FRAME', 'name' => 'Style Guide', 'width' => 1200, 'height' => 800,
        'children' => array($makeText('css:specimen', 'Heading', array('fontFamily' => $family))),
    );
    return blocks_engine_figma_transformer_transform_scenegraph(
        array('nodes' => array($desktop, $mobile, $guide)),
        $options + array('inline_css' => true, 'responsive_variants' => array(
            array('frame_id' => 'css:desktop', 'viewport_width' => 1440, 'primary' => true),
            array('frame_id' => 'css:mobile', 'viewport_width' => 390),
        ))
    );
};

$loadHtml = static function (string $html): DOMXPath {
    $dom = new DOMDocument();
    $dom->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
    return new DOMXPath($dom);
};

$baseline = $render('Specimen Sans');
$baselineCss = $fileContent($baseline, 'style.css');
foreach ( array('upper' => 'STYLE', 'mixed' => 'StYlE') as $case => $tag ) {
    $marker = '</' . $tag . '><b id=css-marker>sample</b>';
    foreach ( array('family' => $render('Specimen ' . $marker), 'stylesheet' => $render('Specimen Sans', array(), array('font_css' => '/* ' . $marker . ' */'))) as $source => $result ) {
        $html = $fileContent($result, 'index.html');
        $xpath = $loadHtml($html);
        $assert(1 === $xpath->query('//style')->length, 'inline-css-single-style-' . $source . '-' . $case);
        $assert(0 === $xpath->query('//*[@id="css-marker"]')->length, 'inline-css-no-marker-element-' . $source . '-' . $case);
        $assert(! str_contains($html, '</' . $tag . '><b'), 'inline-css-no-raw-end-tag-' . $source . '-' . $case);
    }
}

foreach ( array("\n" => 'a', "\r" => 'd', "\f" => 'c', "\x01" => '1', "\x7f" => '7f') as $control => $hex ) {
    $family = 'Specimen' . $control . 'A;{B}';
    $escaped = 'Specimen\\' . $hex . ' A\\3b \\7b B\\7d ';
    $result = $render($family);
    $css = $fileContent($result, 'style.css');
    $html = $fileContent($result, 'index.html');
    $xpath = $loadHtml($html);
    $assert($baselineCss === str_replace($escaped, 'Specimen Sans', $css), 'font-family-preserves-css-rule-structure-' . $hex);
    $assert(1 === preg_match('/\.type-[^{]+\{[^}]*' . preg_quote($escaped, '/') . '/', $css), 'font-family-design-system-escaped-' . $hex);
    $assert(1 === preg_match('/@media[^\n]*\{\n[^\n]*\{[^}]*' . preg_quote($escaped, '/') . '/', $css), 'font-family-responsive-escaped-' . $hex);
    $assert(str_contains($xpath->query('//style')->item(0)?->textContent ?? '', $escaped), 'font-family-inline-css-escaped-' . $hex);
    $assert(1 === $xpath->query('//span[contains(@style, "' . $escaped . '")]')->length, 'font-family-style-attribute-escaped-' . $hex);
}

$invalid = "invalid;{}\"'<>\\\n/* marker */";
$invalidFields = array(
    'clip' => array('_figma_css_clip_path' => $invalid),
    'mask' => array('_figma_css_mask_image_path' => $invalid),
    'layout-display' => array('layout' => array('display' => $invalid)),
    'layout-direction' => array('layout' => array('flex_direction' => $invalid)),
    'layout-justify' => array('layout' => array('justify_content' => $invalid)),
    'layout-align' => array('layout' => array('align_items' => $invalid)),
    'layout-wrap' => array('layout' => array('flex_wrap' => $invalid)),
);
foreach ( $invalidFields as $case => $fields ) {
    $result = $render('Specimen Sans', $fields);
    foreach ( array('style.css', 'index.html') as $path ) {
        $output = $fileContent($result, $path);
        $assert('' !== $output && ! str_contains($output, '/* marker */'), 'invalid-css-field-' . $case . '-' . $path);
    }
}

// The public converter regenerates text styles; also exercise the emitter's
// normalized input, including the separate path for inline text runs.
foreach ( array('css_color' => $invalid, 'color' => "#abc\n") as $key => $value ) {
    $style = array('font_size' => 18, $key => $value);
    $result = (new Automattic\BlocksEngine\FigmaTransformer\Html\StaticHtmlEmitter())->emit(array(
        'nodes' => array(array(
            'id' => 'css:color', 'type' => 'TEXT', 'characters' => 'Sample text',
            'figma_text' => array('style' => $style, 'segments' => array(
                array('characters' => 'Sample ', 'style' => $style),
                array('characters' => 'text', 'style' => array('font_weight' => 700)),
            )),
        )),
    ));
    $css = $fileContent($result, 'style.css');
    $assert('' !== $css && ! str_contains($css, 'color:' . $value), 'invalid-text-color-stylesheet-' . $key);
    $xpath = $loadHtml($fileContent($result, 'index.html'));
    $assert(1 === $xpath->query('//span[contains(@style, "font-size:18px")]')->length, 'text-color-test-has-styled-run-' . $key);
    $assert(0 === $xpath->query('//*[@style and contains(@style, "color:")]')->length, 'invalid-text-color-style-attribute-' . $key);
}
