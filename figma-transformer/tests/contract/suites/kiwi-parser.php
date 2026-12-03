<?php

declare(strict_types=1);

use Automattic\BlocksEngine\FigmaTransformer\FigFile\FigKiwiDecoder;

require_once __DIR__ . '/../KiwiParserContract.php';

blocks_engine_figma_transformer_run_kiwi_parser_contract($assert, $fileContent);

// ---------------------------------------------------------------------------
// Figma Dev Mode status (#280): decode -> normalize -> select -> diagnose.
// ---------------------------------------------------------------------------

// DECODE: the extended field policy carries sectionStatus through the REAL
// generic Kiwi decoder, and the enum resolves to its token string.
$devStatusDecoder = new FigKiwiDecoder();
$devStatusSchema = $devStatusDecoder->decodeSchema(blocks_engine_figma_transformer_kiwi_dev_status_schema_fixture());
$assert(null !== ($devStatusSchema['schema'] ?? null), 'dev-status-kiwi-schema-decodes');
$devStatusMessage = $devStatusDecoder->decodeMessageSelective(
    blocks_engine_figma_transformer_kiwi_dev_status_message_fixture(),
    $devStatusSchema['schema'] ?? array()
);
$devStatusNodeChange = $devStatusMessage['message']['nodeChanges'][0] ?? array();
$assert('DOCUMENT' === ($devStatusMessage['message']['type'] ?? null), 'dev-status-kiwi-message-root-decodes');
$assert('SECTION' === ($devStatusNodeChange['type'] ?? null), 'dev-status-kiwi-section-node-decodes');
$assert('COMPLETED' === ($devStatusNodeChange['sectionStatus'] ?? null), 'dev-status-field-policy-carries-section-status');

// Stroke geometry (#328): the extended field policy must carry strokeWeight,
// strokeAlign and dashPattern through the REAL generic Kiwi decoder. Before the
// whitelist fix these were skipped and every border defaulted to 1px.
$strokeDecoder = new FigKiwiDecoder();
$strokeSchema  = $strokeDecoder->decodeSchema(blocks_engine_figma_transformer_kiwi_stroke_schema_fixture());
$assert(null !== ($strokeSchema['schema'] ?? null), 'stroke-kiwi-schema-decodes');
$strokeMessage = $strokeDecoder->decodeMessageSelective(
    blocks_engine_figma_transformer_kiwi_stroke_message_fixture(),
    $strokeSchema['schema'] ?? array()
);
$strokeNodeChange = $strokeMessage['message']['nodeChanges'][0] ?? array();
$assert('RECTANGLE' === ($strokeNodeChange['type'] ?? null), 'stroke-kiwi-node-decodes');
$assert(3.0 === round((float) ($strokeNodeChange['strokeWeight'] ?? 0.0), 4), 'stroke-field-policy-carries-stroke-weight');
$assert('INSIDE' === ($strokeNodeChange['strokeAlign'] ?? null), 'stroke-field-policy-carries-stroke-align');
$assert(
    array(4.0, 2.0) === array_map(static fn ($value): float => round((float) $value, 4), is_array($strokeNodeChange['dashPattern'] ?? null) ? $strokeNodeChange['dashPattern'] : array()),
    'stroke-field-policy-carries-dash-pattern'
);

// Component-property text overrides: the normalizer already resolves instance
// text assignments from these Kiwi fields, so selective decode must carry the
// exact nested structures instead of dropping them for oversized messages.
$componentPropDecoder = new FigKiwiDecoder();
$componentPropSchema = $componentPropDecoder->decodeSchema(blocks_engine_figma_transformer_kiwi_component_prop_schema_fixture());
$assert(null !== ($componentPropSchema['schema'] ?? null), 'component-prop-kiwi-schema-decodes');
$componentPropMessage = $componentPropDecoder->decodeMessageSelective(
    blocks_engine_figma_transformer_kiwi_component_prop_message_fixture(),
    $componentPropSchema['schema'] ?? array()
);
$componentPropNodeChange = $componentPropMessage['message']['nodeChanges'][0] ?? array();
$componentPropAssignment = $componentPropNodeChange['componentPropAssignments'][0] ?? array();
$componentPropRef = $componentPropNodeChange['componentPropRefs'][0] ?? array();
$assert(array('sessionID' => 9, 'localID' => 10) === ($componentPropAssignment['defID'] ?? null), 'component-prop-field-policy-carries-assignment-def-id');
$assert('Selected label' === ($componentPropAssignment['value']['textValue']['characters'] ?? null), 'component-prop-field-policy-carries-text-value');
$assert('Selected label via variable' === ($componentPropAssignment['varValue']['value']['textDataValue']['characters'] ?? null), 'component-prop-field-policy-carries-var-value-text-data');
$assert(array('sessionID' => 9, 'localID' => 10) === ($componentPropRef['defID'] ?? null), 'component-prop-field-policy-carries-ref-def-id');
$assert('TEXT_DATA' === ($componentPropRef['componentPropNodeField'] ?? null), 'component-prop-field-policy-carries-text-ref-field');
$assert('raw' === ($componentPropNodeChange['pluginData'] ?? null), 'component-prop-field-policy-carries-adjacent-plugin-data');
