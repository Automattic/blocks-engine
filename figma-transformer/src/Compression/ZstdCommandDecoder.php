<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\FigmaTransformer\Compression;

/**
 * Explicit operator-provided zstd command adapter.
 */
final class ZstdCommandDecoder
{
    /**
     * @param array<int, string> $command Command argv, not a shell string.
     */
    public function __construct(private readonly array $command)
    {
    }

    /**
     * @param array<string, mixed> $context
     * @return array{data: string|null, diagnostics: array<int, array<string, mixed>>}
     */
    public function __invoke(string $payload, array $context): array
    {
        if ( empty($this->command) || '' === (string) $this->command[0] ) {
            return array(
                'data'        => null,
                'diagnostics' => array($this->diagnostic('figma_transformer_zstd_command_missing', 'Configured Zstandard command is empty.', $context)),
            );
        }

        $maxDecodedBytes = (int) ($context['max_decoded_bytes'] ?? 0);
        $maxDecodedBytes = $maxDecodedBytes > 0 ? min(PHP_INT_MAX - 1, $maxDecodedBytes) : ZstdCapability::DEFAULT_MAX_DECODED_BYTES;
        if ( str_starts_with($payload, "\x28\xb5\x2f\xfd") ) {
            $preflight = ZstdFramePreflight::check($payload, $maxDecodedBytes);
            if ( true !== $preflight ) {
                return array('data' => null, 'diagnostics' => array($this->diagnostic(
                    false === $preflight ? 'figma_transformer_zstd_command_output_preflight_failed' : 'figma_transformer_zstd_command_failed',
                    false === $preflight ? 'Zstandard frame exceeds the safe output or decoder window limit.' : 'Zstandard frame is malformed or unsupported.',
                    $context
                )));
            }
        }

        $input = tmpfile();
        $stderr = fopen(PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'wb');
        if ( false === $input || false === $stderr || fwrite($input, $payload) !== strlen($payload) || ! rewind($input) ) {
            return array(
                'data'        => null,
                'diagnostics' => array($this->diagnostic('figma_transformer_zstd_command_tempfile_failed', 'Could not prepare Zstandard command input.', $context)),
            );
        }

        $process = @proc_open($this->command, array($input, array('pipe', 'w'), $stderr), $pipes);
        fclose($input);
        fclose($stderr);
        if ( ! is_resource($process) ) {

            return array(
                'data'        => null,
                'diagnostics' => array($this->diagnostic('figma_transformer_zstd_command_open_failed', 'Configured Zstandard command could not be started.', $context)),
            );
        }

        $decoded = BoundedOutput::read($pipes[1], $maxDecodedBytes);
        $exceeded = is_string($decoded) && strlen($decoded) > $maxDecodedBytes;
        if ( $exceeded || false === $decoded ) {
            proc_terminate($process, 9);
        }
        fclose($pipes[1]);
        $exitCode = proc_close($process);
        if ( $exceeded ) {

            return array(
                'data'        => null,
                'diagnostics' => array(
                    $this->diagnostic(
                        'figma_transformer_zstd_command_output_preflight_failed',
                        'Configured Zstandard command stopped after exceeding the safe output limit.',
                        array_merge(
                            $context,
                            array(
                                'decoded_bytes'     => strlen($decoded),
                                'max_decoded_bytes' => $maxDecodedBytes,
                            )
                        )
                    ),
                ),
            );
        }

        if ( 0 !== $exitCode || ! is_string($decoded) ) {
            return array(
                'data'        => null,
                'diagnostics' => array(
                    $this->diagnostic(
                        'figma_transformer_zstd_command_failed',
                        'Configured Zstandard command failed to decode the payload.',
                        array_merge(
                            $context,
                            array(
                                'exit_code'      => $exitCode,
                            )
                        )
                    ),
                ),
            );
        }

        return array(
            'data'        => $decoded,
            'diagnostics' => array(
                $this->diagnostic('figma_transformer_zstd_command_used', 'Zstandard chunk decoded by a configured command adapter.', $context),
            ),
        );
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function diagnostic(string $code, string $message, array $context): array
    {
        return array(
            'code'    => $code,
            'message' => $message,
            'source'  => 'ZstdCommandDecoder',
            'context' => array_merge(
                $context,
                array(
                    'command' => $this->redactedCommand(),
                )
            ),
        );
    }

    /**
     * @return array<int, string>
     */
    private function redactedCommand(): array
    {
        return array_map(
            static fn (string $part): string => preg_match('/(token|secret|password|key)=/i', $part) ? '[redacted]' : $part,
            $this->command
        );
    }
}
