<?php
declare(strict_types=1);

/**
 * A choice group built from generic elements names itself with an ARIA group
 * role and accessible name instead of a fieldset legend. The control topology
 * carries that role and name on the group wrapper, so a consumer can label the
 * group as one field instead of flattening it into anonymous choices.
 */

require __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormControlTopologyBuilder;

$assertions = 0;
$failures = array();
$assert = static function (bool $condition, string $label) use (&$assertions, &$failures): void {
    ++$assertions;
    if ( ! $condition ) {
        $failures[] = 'FAIL [' . $label . ']';
    }
};

$topology = static function (string $html): array {
    $document = new DOMDocument();
    $document->loadHTML('<?xml encoding="utf-8" ?><body>' . $html . '</body>', LIBXML_NOERROR | LIBXML_NOWARNING);
    $form = $document->getElementsByTagName('form')->item(0);
    if ( ! $form instanceof DOMElement ) {
        throw new RuntimeException('No form parsed');
    }
    return (new FormControlTopologyBuilder())->build($form);
};
$groupNode = static function (array $topology): array {
    foreach ( $topology['nodes'] as $node ) {
        if ( isset($node['group_role']) ) {
            return $node;
        }
    }
    return array();
};

$pills = static fn (string $attributes, string $role = 'radio', string $type = 'radio'): string => '<form><section><div><span id="attend-caption">Will you attend?</span></div>'
    . '<div role="' . $role . 'group" ' . $attributes . '>'
    . '<button type="button" role="' . $role . '"><input type="' . $type . '" name="attending" value="Yes" aria-hidden="true" tabindex="-1"><span>Yes</span></button>'
    . '<button type="button" role="' . $role . '"><input type="' . $type . '" name="attending" value="No" aria-hidden="true" tabindex="-1"><span>No</span></button>'
    . '</div></section><input type="text" name="name"></form>';

$labelled = $topology($pills('aria-label="Will you attend?"'));
$node = $groupNode($labelled);
$assert('radiogroup' === ($node['group_role'] ?? null), 'a radiogroup wrapper reports its ARIA group role');
$assert('Will you attend?' === ($node['group_label'] ?? null), 'a radiogroup wrapper carries its aria-label as the group label');
$assert('div' === ($node['tag'] ?? null) && ! isset($node['legend']) && ! isset($node['fieldset_semantics']), 'an ARIA group is not reported as a fieldset');

$byReference = $groupNode($topology($pills('aria-labelledby="attend-caption" aria-label="ignored"')));
$assert('Will you attend?' === ($byReference['group_label'] ?? null), 'aria-labelledby names the group ahead of aria-label');

$checkboxes = $groupNode($topology(str_replace('role="checkboxgroup"', 'role="group"', $pills('aria-label="Which events?"', 'checkbox', 'checkbox'))));
$assert('group' === ($checkboxes['group_role'] ?? null) && 'Which events?' === ($checkboxes['group_label'] ?? null), 'a generic group of checkboxes carries its role and name');

$unnamed = $groupNode($topology($pills('')));
$assert('radiogroup' === ($unnamed['group_role'] ?? null) && ! array_key_exists('group_label', $unnamed), 'an unnamed group reports its role without a label');

$oversized = $groupNode($topology($pills('aria-label="' . str_repeat('x', 201) . '"')));
$assert(! array_key_exists('group_label', $oversized), 'an oversized group name is dropped, not truncated');

$plain = $topology(str_replace('role="radiogroup"', '', $pills('aria-label="Will you attend?"')));
$assert(array() === $groupNode($plain), 'a wrapper without a group role carries no group label');

// A fieldset is a group without an explicit role. Named by a caption outside
// it, it reports that name whatever its choices submit as.
$choices = static fn (string $attributes, string $type, array $names): string => '<fieldset ' . $attributes . '>' . implode('', array_map(
    static fn (string $name): string => '<div><label><input type="' . $type . '" name="' . $name . '" value="' . $name . '">' . $name . '</label></div>',
    $names
)) . '</fieldset>';
$caption = '<div><label id="days-caption" for="days">Which days?<span aria-hidden="true">*</span></label></div>';
$days = $choices('id="days" aria-labelledby="days-caption"', 'checkbox', array( 'Monday', 'Tuesday' ));
$fieldset = $groupNode($topology('<form>' . $caption . $days . '</form>'));
$assert('fieldset' === ($fieldset['tag'] ?? null) && 'group' === ($fieldset['group_role'] ?? null) && 'Which days?*' === ($fieldset['group_label'] ?? null), 'a fieldset labelled from outside is a named group');
$assert('plain_group' === ($fieldset['fieldset_semantics'] ?? null) && ! isset($fieldset['legend']), 'a fieldset named by reference is not reported as having a legend');
$assert('Days' === ($groupNode($topology('<form>' . $choices('aria-label="Days"', 'checkbox', array( 'a', 'b' )) . '</form>'))['group_label'] ?? null), 'aria-label names a fieldset');
$assert('radiogroup' === ($groupNode($topology('<form>' . $choices('aria-label="Size"', 'radio', array( 'size', 'size' )) . '</form>'))['group_role'] ?? null), 'a named fieldset of one radio question is a radiogroup');
$assert(array() === $groupNode($topology('<form>' . $choices('', 'checkbox', array( 'a', 'b' )) . '</form>')), 'an unnamed fieldset stays a plain wrapper');
$legend = str_replace('<fieldset aria-label="Ignored">', '<fieldset aria-label="Ignored"><legend>Days</legend>', $choices('aria-label="Ignored"', 'checkbox', array( 'a', 'b' )));
$legendNode = $topology('<form>' . $legend . '</form>')['nodes'][0];
$assert('Days' === ($legendNode['legend'] ?? null) && ! isset($legendNode['group_role']), 'a legend stays the caption of its fieldset');

// Through the public transform the caption is represented by its group, and only
// there. A heading over mixed controls is still copy of its own.
$form = static function (string $fields, string $before = ''): array {
    $result = (new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer())->transform('<main>' . $before . '<form method="post" action="/book"><input type="text" name="visitor" aria-label="Name">' . $fields . '<textarea name="note" aria-label="Note"></textarea><button type="submit">Send</button></form></main>')->toArray();
    foreach ( array_reverse($result['fallbacks']) as $fallback ) {
        if ( isset($fallback['form'], $fallback['control_topology']) ) {
            return $fallback;
        }
    }
    throw new RuntimeException('No form finding');
};
$found = $form($caption . $days);
$assert(! isset($found['form']['unrepresented_context']), 'the caption of a named choice fieldset is represented');
$assert('Which days?*' === ($groupNode($found['control_topology'])['group_label'] ?? null), 'the transform publishes the fieldset name');
$copy = $form($caption . $days, '<form method="post" action="/book"><input type="text" name="visitor" aria-label="Name">' . str_replace('Which days?', 'First copy', $caption) . $days . '<button type="submit">Send</button></form>');
$assert('Which days?*' === ($groupNode($copy['control_topology'])['group_label'] ?? null) && ! isset($copy['form']['unrepresented_context']), 'a repeated id names the caption in the same form');
$mixed = $form('<label id="s">Your visit</label><fieldset aria-labelledby="s"><input type="text" name="city" aria-label="City"><label><input type="checkbox" name="a">A</label><label><input type="checkbox" name="b">B</label></fieldset>');
$assert(array( 'Your visit' ) === array_column($mixed['form']['unrepresented_context'] ?? array(), 'text'), 'the caption of a fieldset with mixed controls stays reported');

// The producer contract admits the new keys and rejects a label without a role.
$valid = true;
try {
    FormControlTopologyBuilder::assertValid($labelled, 5);
} catch ( InvalidArgumentException ) {
    $valid = false;
}
$assert($valid, 'a topology carrying a group role and label satisfies the producer contract');
$orphanLabel = $labelled;
foreach ( $orphanLabel['nodes'] as &$candidate ) {
    if ( isset($candidate['group_role']) ) {
        unset($candidate['group_role']);
    }
}
unset($candidate);
$rejected = false;
try {
    FormControlTopologyBuilder::assertValid($orphanLabel, 5);
} catch ( InvalidArgumentException ) {
    $rejected = true;
}
$assert($rejected, 'a group label without an ARIA group role violates the producer contract');

if ( $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}

echo 'Form control topology group label tests: ' . $assertions . " passed\n";
