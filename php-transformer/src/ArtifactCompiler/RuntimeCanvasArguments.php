<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Support\RuntimeSelectorVocabulary;

/** Bounded cross-script corroboration of canvas arguments. */
final class RuntimeCanvasArguments
{
    /** @param iterable<string> $scripts @return list<string> */
    public static function selectors(iterable $scripts): array
    {
        $combined = '';
        foreach ($scripts as $script) {
            if (strlen($combined) + strlen($script) + 1 > RuntimeScriptEvidenceAnalyzer::MAX_SCRIPT_BYTES) return array();
            $combined .= $script . "\n";
        }
        if (!preg_match('/\.\s*getContext\s*\(/', $combined)) return array();

        $selectors = $used = array();
        // Consume a call's argument run once, stopping at the first close or
        // statement boundary, including on incomplete input.
        $call = '/\b[A-Za-z_$][\w$]*+\s*\(([^;)]*+)/';
        if (preg_match_all($call, $combined, $calls, PREG_SET_ORDER)) foreach ($calls as $match) {
            $arguments = $match[1];
            if (preg_match('/document\s*\.\s*getElementById\s*\(\s*(["\'])([A-Za-z][\w-]*)\1\s*$/', $arguments, $id)) $selectors['#' . $id[2]] = true;
            if (preg_match_all('/\b[A-Za-z_$][\w$]*+/', $arguments, $names)) foreach ($names[0] as $name) $used[$name] = true;
        }
        $lookup = '/\b(?:const|let|var)\s+([A-Za-z_$][\w$]*)\s*=\s*document\s*\.\s*(?:getElementById\s*\(\s*(["\'])([A-Za-z][\w-]*)\2\s*\)|querySelector\s*\(\s*(["\'])(' . RuntimeSelectorVocabulary::scriptSelectorPattern() . ')\4\s*\))/';
        if (preg_match_all($lookup, $combined, $assignments, PREG_SET_ORDER)) foreach ($assignments as $assignment) {
            if (isset($used[$assignment[1]])) $selectors['' !== $assignment[3] ? '#' . $assignment[3] : $assignment[5]] = true;
        }
        return array_keys($selectors);
    }
}
