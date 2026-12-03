<?php

declare(strict_types=1);

require_once __DIR__ . '/../../figma-transformer.php';
require_once __DIR__ . '/../../scripts/figma-fixture-selection.php';
require_once __DIR__ . '/SyntheticFigKiwiFixtureBuilder.php';

/**
 * Run each suite in its own scope so that fixture state cannot leak between suites.
 *
 * @param list<string> $failures
 */
function blocks_engine_figma_transformer_run_contract_suite(string $suitePath, array &$failures): void
{
    $assert = static function (bool $condition, string $message) use (&$failures): void {
        if ( ! $condition ) {
            $failures[] = $message;
        }
    };

    $fileContent = static function (array $result, string $path): string {
        return blocks_engine_figma_transformer_contract_file_content($result, $path);
    };
    $findVisualNode = static function (array $result, string $id): ?array {
        return blocks_engine_figma_transformer_contract_find_visual_node($result, $id);
    };

    $artifactQualitySignalCodes = static function (array $result): array {
        return blocks_engine_figma_transformer_contract_artifact_quality_signal_codes($result);
    };
    $artifactQualitySignal = static function (array $result, string $code): ?array {
        return blocks_engine_figma_transformer_contract_artifact_quality_signal($result, $code);
    };

    $vectorCommandBlob = chr(1) . pack('g', 0.0) . pack('g', 0.0)
        . chr(2) . pack('g', 10.0) . pack('g', 0.0)
        . chr(2) . pack('g', 10.0) . pack('g', 10.0)
        . chr(0);

    $externalizedVectorPath = 'M 0.0000 0.0000' . str_repeat(' L 10.000001 10.000001', 12000) . ' Z';
    $simpleRectNetworkPrefix = hex2bin('0400000004000000000000000000000000000000000000000000000000008043');
    $simpleRectNetworkBlob = str_pad(false === $simpleRectNetworkPrefix ? '' : $simpleRectNetworkPrefix, 172, "\0");

    require $suitePath;
}

/**
 * @param array<string, mixed> $scenegraph
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function blocks_engine_figma_transformer_contract_transform(array $scenegraph, array $options = array()): array
{
    return blocks_engine_figma_transformer_transform_scenegraph($scenegraph, $options);
}

/**
 * @param array<string, mixed> $result
 */
function blocks_engine_figma_transformer_contract_file_content(array $result, string $path): string
{
    foreach ( $result['files'] ?? array() as $file ) {
        if ( is_array($file) && $path === ($file['path'] ?? null) ) {
            return (string) ($file['content'] ?? '');
        }
    }

    return '';
}

/**
 * @param array<int, mixed> $visualNodeMap
 * @return array<string, mixed>|null
 */
function blocks_engine_figma_transformer_contract_find_visual_node_in_map(array $visualNodeMap, string $id): ?array
{
    foreach ( $visualNodeMap as $node ) {
        if ( is_array($node) && $id === ($node['id'] ?? null) ) {
            return $node;
        }
    }

    return null;
}

/**
 * @param array<string, mixed> $result
 * @return array<string, mixed>|null
 */
function blocks_engine_figma_transformer_contract_find_visual_node(array $result, string $id): ?array
{
    $visualNodeMap = $result['source_reports']['figma']['html']['visual_node_map'] ?? array();
    return blocks_engine_figma_transformer_contract_find_visual_node_in_map(is_array($visualNodeMap) ? $visualNodeMap : array(), $id);
}

/**
 * @param array<string, mixed> $result
 * @return array<int, string>
 */
function blocks_engine_figma_transformer_contract_artifact_quality_signal_codes(array $result): array
{
    $signals = $result['source_reports']['figma']['html']['transform_diagnostics']['artifact_quality']['signals'] ?? array();
    return array_values(array_map(
        static fn (array $signal): string => (string) ($signal['code'] ?? ''),
        is_array($signals) ? $signals : array()
    ));
}

/**
 * @param array<string, mixed> $result
 * @return array<string, mixed>|null
 */
function blocks_engine_figma_transformer_contract_artifact_quality_signal(array $result, string $code): ?array
{
    $signals = $result['source_reports']['figma']['html']['transform_diagnostics']['artifact_quality']['signals'] ?? array();
    foreach ( is_array($signals) ? $signals : array() as $signal ) {
        if ( is_array($signal) && $code === ($signal['code'] ?? null) ) {
            return $signal;
        }
    }

    return null;
}

/**
 * @param array<string, mixed> $result
 * @return array<string, mixed>
 */
function blocks_engine_figma_transformer_contract_transform_diagnostics(array $result): array
{
    $diagnostics = $result['source_reports']['figma']['html']['transform_diagnostics'] ?? array();
    return is_array($diagnostics) ? $diagnostics : array();
}

/**
 * @param callable(bool, string): void $assert
 * @param array<string, mixed> $diagnostics
 */
function blocks_engine_figma_transformer_contract_assert_diagnostic_envelope(callable $assert, array $diagnostics, string $schema, string $messagePrefix): void
{
    $assert($schema === ($diagnostics['schema'] ?? null), $messagePrefix . '-schema');
    $assert(is_array($diagnostics['artifact_quality'] ?? null), $messagePrefix . '-artifact-quality-envelope');
    $assert(is_array($diagnostics['diagnostic_codes'] ?? null), $messagePrefix . '-diagnostic-codes-envelope');
}

/**
 * @param callable(bool, string): void $assert
 * @param array<string, mixed> $diagnostics
 */
function blocks_engine_figma_transformer_contract_assert_diagnostic_summary_envelope(callable $assert, array $diagnostics, string $schema, string $messagePrefix): void
{
    $assert($schema === ($diagnostics['schema'] ?? null), $messagePrefix . '-schema');
    $assert(is_array($diagnostics['artifact_quality_summary'] ?? null), $messagePrefix . '-artifact-quality-summary-envelope');
}

/**
 * @param array<string, mixed> $diagnostics
 * @param array<int, string|int> $path
 * @return mixed|null
 */
function blocks_engine_figma_transformer_contract_diagnostic_value(array $diagnostics, array $path)
{
    $value = $diagnostics;
    foreach ( $path as $segment ) {
        if ( ! is_array($value) || ! array_key_exists($segment, $value) ) {
            return null;
        }
        $value = $value[$segment];
    }

    return $value;
}

/**
 * @param callable(bool, string): void $assert
 * @param array<string, mixed> $diagnostics
 * @param array<int, string|int> $path
 * @param mixed $expected
 */
function blocks_engine_figma_transformer_contract_assert_diagnostic_value(callable $assert, array $diagnostics, array $path, $expected, string $message): void
{
    $assert($expected === blocks_engine_figma_transformer_contract_diagnostic_value($diagnostics, $path), $message);
}

/**
 * @param callable(bool, string): void $assert
 * @param array<string, mixed> $result
 */
function blocks_engine_figma_transformer_contract_assert_quality_signal(callable $assert, array $result, string $code, string $message): void
{
    $assert(in_array($code, blocks_engine_figma_transformer_contract_artifact_quality_signal_codes($result), true), $message);
}

/**
 * @param callable(bool, string): void $assert
 * @param array<string, mixed> $result
 */
function blocks_engine_figma_transformer_contract_assert_no_quality_signal(callable $assert, array $result, string $code, string $message): void
{
    $assert(! in_array($code, blocks_engine_figma_transformer_contract_artifact_quality_signal_codes($result), true), $message);
}

/**
 * @param array<string, mixed> $payload
 */
function blocks_engine_figma_transformer_contract_json_fixture(string $prefix, array $payload): string
{
    $path = sys_get_temp_dir() . '/' . $prefix . '-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.json';
    file_put_contents($path, json_encode($payload, JSON_THROW_ON_ERROR));

    return $path;
}

/**
 * @param array<int, string> $args
 * @return array<string, mixed>|null
 */
function blocks_engine_figma_transformer_contract_run_json_script(string $script, string $inputPath, array $args = array()): ?array
{
    $command = escapeshellarg(PHP_BINARY)
        . ' ' . escapeshellarg($script)
        . ' ' . escapeshellarg($inputPath);

    foreach ( $args as $arg ) {
        $command .= ' ' . $arg;
    }

    $output = shell_exec($command);
    $decoded = is_string($output) ? json_decode($output, true) : null;

    return is_array($decoded) ? $decoded : null;
}

/**
 * @param array<string, mixed> $payload
 * @param array<int, string>  $args
 * @return array<string, mixed>|null
 */
function blocks_engine_figma_transformer_contract_run_json_fixture_script(string $prefix, string $script, array $payload, array $args = array()): ?array
{
    $fixturePath = blocks_engine_figma_transformer_contract_json_fixture($prefix, $payload);
    try {
        return blocks_engine_figma_transformer_contract_run_json_script($script, $fixturePath, $args);
    } finally {
        @unlink($fixturePath);
    }
}

/**
 * @param array<int, mixed> $nodeTraces
 * @return array<string, mixed>|null
 */
function blocks_engine_figma_transformer_contract_find_trace_node(array $nodeTraces, string $id): ?array
{
    foreach ( $nodeTraces as $nodeTrace ) {
        if ( is_array($nodeTrace) && $id === ($nodeTrace['id'] ?? null) ) {
            return $nodeTrace;
        }
    }

    return null;
}

/**
 * @param array<string, array<string, mixed>> $fields
 * @return array<string, mixed>
 */
function blocks_engine_figma_transformer_contract_find_named_field(array $fields, string $fieldName): array
{
    foreach ( $fields as $field ) {
        if ( $fieldName === ($field['field'] ?? null) ) {
            return $field;
        }
    }

    return array();
}

/**
 * @param callable(bool, string): void $assert
 * @param array<string, mixed>|null $node
 * @param array<string, float> $expectedRect
 */
function blocks_engine_figma_transformer_contract_assert_node_rect(callable $assert, ?array $node, array $expectedRect, string $message): void
{
    $assert($expectedRect === ($node['rect'] ?? null), $message);
}

function blocks_engine_figma_transformer_contract_css_rule(string $css, string $selector): string
{
    if ( 1 > preg_match_all('/' . preg_quote($selector, '/') . '\{([^}]*)\}/', $css, $matches) ) {
        return '';
    }

    return implode(';', array_map('strval', $matches[1]));
}

/**
 * @param callable(bool, string): void $assert
 */
function blocks_engine_figma_transformer_contract_assert_css_rule_exists(callable $assert, string $css, string $selector, string $message): void
{
    $assert('' !== blocks_engine_figma_transformer_contract_css_rule($css, $selector), $message);
}

/**
 * @param callable(bool, string): void $assert
 */
function blocks_engine_figma_transformer_contract_assert_css_rule_absent(callable $assert, string $css, string $selector, string $message): void
{
    $assert('' === blocks_engine_figma_transformer_contract_css_rule($css, $selector), $message);
}

/**
 * @param callable(bool, string): void $assert
 * @param array<int, string> $declarations
 */
function blocks_engine_figma_transformer_contract_assert_css_rule_contains(callable $assert, string $css, string $selector, array $declarations, string $messagePrefix): void
{
    $rule = blocks_engine_figma_transformer_contract_css_rule($css, $selector);
    $assert('' !== $rule, $messagePrefix . '-rule-exists');
    foreach ( $declarations as $declaration ) {
        $assert(str_contains($rule, $declaration), $messagePrefix . '-' . str_replace(array(':', ';'), '-', $declaration));
    }
}

/**
 * @param callable(bool, string): void $assert
 * @param array<int, string> $declarations
 */
function blocks_engine_figma_transformer_contract_assert_css_rule_omits(callable $assert, string $css, string $selector, array $declarations, string $messagePrefix): void
{
    $rule = blocks_engine_figma_transformer_contract_css_rule($css, $selector);
    foreach ( $declarations as $declaration ) {
        $assert(! str_contains($rule, $declaration), $messagePrefix . '-omits-' . str_replace(array(':', ';'), '-', $declaration));
    }
}

/**
 * @param callable(bool, string): void $assert
 */
function blocks_engine_figma_transformer_contract_assert_tag_count(callable $assert, string $html, string $tag, int $expected, string $message): void
{
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML($html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();

    $assert($expected === $dom->getElementsByTagName($tag)->length, $message);
}

function blocks_engine_figma_transformer_kiwi_chunk(string $payload): string
{
    return pack('V', strlen($payload)) . $payload;
}

function blocks_engine_figma_transformer_wire_varint(int $value): string
{
    $bytes = '';
    do {
        $byte = $value & 0x7f;
        $value = intdiv($value, 128);
        if ( $value > 0 ) {
            $byte |= 0x80;
        }
        $bytes .= chr($byte);
    } while ( $value > 0 );

    return $bytes;
}

function blocks_engine_figma_transformer_wire_varint_signed(int $value): string
{
    return blocks_engine_figma_transformer_wire_varint($value < 0 ? ((~$value) << 1) | 1 : $value << 1);
}

function blocks_engine_figma_transformer_kiwi_string(string $value): string
{
    return $value . "\0";
}

function blocks_engine_figma_transformer_kiwi_schema_field(string $name, int $type, bool $isArray, int $value): string
{
    return blocks_engine_figma_transformer_kiwi_string($name)
        . blocks_engine_figma_transformer_wire_varint_signed($type)
        . chr($isArray ? 1 : 0)
        . blocks_engine_figma_transformer_wire_varint($value);
}

/**
 * Encode a float using Kiwi's varFloat format (the inverse of
 * {@see FigKiwiByteReader::readVarFloat()}): rotate the IEEE-754 bits left by 9
 * so the sign/exponent land in the low byte, and collapse exact 0.0 to one byte.
 */
function blocks_engine_figma_transformer_kiwi_varfloat(float $value): string
{
    $bits = unpack('V', pack('f', $value));
    $raw = is_array($bits) ? (int) $bits[1] : 0;
    if ( 0 === $raw ) {
        return chr(0);
    }

    $rotated = ( ( $raw << 9 ) & 0xffffffff ) | ( ( $raw >> 23 ) & 0x1ff );
    return pack('V', $rotated);
}

/**
 * Encode a float in the Kiwi "compressed float" form that
 * {@see FigKiwiByteReader::readVarFloat()} consumes: a single 0 byte for zero,
 * otherwise the IEEE-754 bits rotated right by 23 and emitted little-endian.
 */
function blocks_engine_figma_transformer_kiwi_float(float $value): string
{
    if ( 0.0 === $value ) {
        return chr(0);
    }

    $bits = unpack('V', pack('f', $value));
    $ieee = is_array($bits) ? (int) $bits[1] : 0;
    // Inverse of the decoder's rotate-left-by-23 so the round trip reproduces $value.
    $rotated = ( ( $ieee << 9 ) & 0xffffffff ) | ( ( $ieee >> 23 ) & 0x1ff );
    return pack('V', $rotated);
}

function blocks_engine_figma_transformer_kiwi_inventory_format_guid(mixed $guid): ?string
{
    if ( ! is_array($guid) || ! isset($guid['sessionID'], $guid['localID']) ) {
        return null;
    }
    return (string) $guid['sessionID'] . ':' . (string) $guid['localID'];
}
