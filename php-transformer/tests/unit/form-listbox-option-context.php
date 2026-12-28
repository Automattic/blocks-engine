<?php
declare(strict_types=1);

/**
 * Option copy inside a listbox popup owned by a field control is that
 * control's auxiliary option set (a country-code selector, for one), not
 * free form context. It must not be reported as form_field_context_unrepresented.
 * Copy that no control owns is still named. See blocks-engine#2195.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$passes = 0;
$assert = static function (bool $ok, string $message, string $detail = '') use (&$failures, &$passes): void {
    if ( $ok ) {
        ++$passes;
        return;
    }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ( '' !== $detail ? ' - ' . $detail : '' ) . PHP_EOL);
};

$optionRows = static function (int $count, bool $selectFirst = false): string {
    $html = '';
    for ( $index = 0; $index < $count; ++$index ) {
        $name = 'Country name ' . $index . ' region';
        $dial = '+' . ( 90 + $index );
        $selected = $selectFirst && 0 === $index ? 'true' : 'false';
        $html .= '<div role="option" aria-selected="' . $selected . '"><span>' . $name . '</span><span>' . $dial . '</span></div>';
    }

    return $html;
};

$diagnostics = static function (array $result): array {
    return array_values(array_filter(
        $result['diagnostics'] ?? array(),
        static fn (array $diagnostic): bool => 'form_field_context_unrepresented' === ( $diagnostic['code'] ?? null )
    ));
};

$compile = static function (string $html): array {
    return ( new ArtifactCompiler() )->compile(array(
        'entrypoint' => 'index.html',
        'files' => array( 'index.html' => $html ),
    ))->toArray();
};

$controlsBy = static function (array $result, string $key): array {
    $fallback = current(array_filter(
        $result['fallbacks'] ?? array(),
        static fn (array $fallback): bool => 'html_form_fallback' === ( $fallback['diagnostic_code'] ?? null )
    ));

    return is_array($fallback) ? array_column($fallback['controls'] ?? array(), null, $key) : array();
};

// Enough option rows that the panel's combined text exceeds a field-description
// bound, so each row would otherwise be an ambiguous description candidate.
$phone = '<main><form method="post" action="/preorder"><div><span>'
    . '<button type="button" aria-haspopup="listbox" aria-expanded="false" aria-label="Phone. Select a country code" data-blocks-engine-capture-listbox-trigger="0"><svg xmlns="http://www.w3.org/2000/svg" width="24" height="24"></svg></button>'
    . '<div hidden data-blocks-engine-capture-listbox-panel="0"><div role="listbox" id="country-codes">' . $optionRows(18, true) . '</div></div>'
    . '</span><input type="tel" name="phone" aria-label="Phone"></div><button type="submit">Send</button></form></main>';
$phoneResult = $compile($phone);
$phoneControls = $controlsBy($phoneResult, 'name');
$phoneTrigger = current(array_filter(
    current(array_filter($phoneResult['fallbacks'] ?? array(), static fn (array $fallback): bool => 'html_form_fallback' === ( $fallback['diagnostic_code'] ?? null )))['controls'] ?? array(),
    static fn (array $control): bool => 'listbox' === ( $control['aria_haspopup'] ?? null )
));
$phoneOptions = is_array($phoneTrigger) ? ( $phoneTrigger['options'] ?? array() ) : array();
$assert(
    is_array($phoneTrigger) && 18 === count($phoneOptions) && 'Country name 0 region+90' === ( $phoneOptions[0]['label'] ?? null ) && true === ( $phoneOptions[0]['selected'] ?? null ) && 'Country name 1 region+91' === ( $phoneOptions[1]['label'] ?? null ),
    'listbox option copy owned by an aria-haspopup=listbox trigger is attributed to that control',
    json_encode($phoneTrigger)
);
$assert(
    ! isset($phoneTrigger['_unresolved_description_candidates']) && ! isset($phoneControls['phone']['description']) && ! isset($phoneControls['phone']['_unresolved_description_candidates']),
    'owned listbox option copy is not an unresolved field description',
    json_encode(array( 'trigger' => $phoneTrigger, 'phone' => $phoneControls['phone'] ?? null ))
);
$assert(
    array() === $diagnostics($phoneResult),
    'a country-code listbox does not fail the import as form_field_context_unrepresented',
    json_encode($diagnostics($phoneResult))
);
$phoneDeclaration = current(array_filter(
    $phoneResult['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(),
    static fn (array $declaration): bool => 'forms' === ( $declaration['type'] ?? null )
));
$phoneEntityTrigger = current(array_filter(
    $phoneDeclaration['payload']['entities'][0]['controls'] ?? array(),
    static fn (array $control): bool => 'listbox' === ( $control['aria_haspopup'] ?? null )
));
$assert(
    is_array($phoneEntityTrigger) && 18 === count($phoneEntityTrigger['options'] ?? array()) && ! array_key_exists('_unresolved_description_candidates', $phoneEntityTrigger),
    'owned listbox options reach the declared generic/forms/v1 entity',
    json_encode($phoneEntityTrigger)
);

// The same ownership holds when the trigger names the listbox with aria-controls
// and the capture attributes are absent.
$controlled = '<main><form method="post" action="/preorder"><div><span>'
    . '<button type="button" aria-haspopup="listbox" aria-controls="country-codes" aria-label="Select a country code"></button>'
    . '<div hidden><div role="listbox" id="country-codes">' . $optionRows(18) . '</div></div>'
    . '</span><input type="tel" name="phone"></div><button type="submit">Send</button></form></main>';
$controlledResult = $compile($controlled);
$controlledTrigger = current(array_filter(
    current(array_filter($controlledResult['fallbacks'] ?? array(), static fn (array $fallback): bool => 'html_form_fallback' === ( $fallback['diagnostic_code'] ?? null )))['controls'] ?? array(),
    static fn (array $control): bool => 'listbox' === ( $control['aria_haspopup'] ?? null )
));
$assert(
    is_array($controlledTrigger) && 18 === count($controlledTrigger['options'] ?? array()) && array() === $diagnostics($controlledResult),
    'aria-controls listbox ownership attributes option copy and does not report it as unrepresented',
    json_encode(array( 'trigger' => $controlledTrigger, 'diagnostics' => $diagnostics($controlledResult) ))
);

// A listbox no field control owns is still unrepresented copy.
$orphan = '<main><form method="post" action="/apply"><div class="field"><label>Notes</label><input type="text" name="notes">'
    . '<div role="listbox">' . $optionRows(18) . '</div></div><button type="submit">Send</button></form></main>';
$orphanResult = $compile($orphan);
$orphanDiagnostics = $diagnostics($orphanResult);
$assert(
    1 === count($orphanDiagnostics) && str_contains((string) ( $orphanDiagnostics[0]['unrepresented_text'][0] ?? '' ), 'Country name 0'),
    'option copy that no listbox trigger owns is still reported',
    json_encode($orphanDiagnostics)
);

// A search box inside a trigger-owned hidden captured panel is popup chrome,
// not an authored field, even with no hidden native select after the panel.
// Deeply nested, it would otherwise truncate the control topology and decline
// the runtime form declaration. See blocks-engine#3930.
$search = '<main><form aria-label="Contact form"><label for="n">Name</label><input id="n" type="text" required><div>'
    . '<button type="button" aria-haspopup="listbox" aria-expanded="false" aria-label="Select a country code" data-blocks-engine-capture-listbox-trigger="0">+1</button>'
    . '<div hidden data-blocks-engine-capture-listbox-panel="0">' . str_repeat('<div>', 15)
    . '<input role="combobox" aria-expanded="true" aria-controls="cc" type="text" aria-label="Search" placeholder="Search">' . str_repeat('</div>', 15)
    . '<div role="listbox" id="cc">' . $optionRows(4) . '</div></div>'
    . '<input type="tel" aria-label="Phone"></div><button type="submit">Send</button></form></main>';
$searchResult = $compile($search);
$searchFallback = current(array_filter(
    $searchResult['fallbacks'] ?? array(),
    static fn (array $fallback): bool => 'html_form_fallback' === ( $fallback['diagnostic_code'] ?? null )
));
$searchControls = is_array($searchFallback) ? ( $searchFallback['controls'] ?? array() ) : array();
$searchLabels = array_map(static fn (array $control): string => (string) ( $control['label'] ?? $control['aria_label'] ?? '' ), $searchControls);
$assert(
    4 === count($searchControls) && ! in_array('Search', $searchLabels, true),
    'a search box inside a trigger-owned captured listbox panel is not an authored control',
    json_encode($searchLabels)
);
$assert(
    is_array($searchFallback) && false === ( $searchFallback['control_topology']['truncated'] ?? null ),
    'popup chrome does not deepen the control topology into truncation',
    json_encode($searchFallback['control_topology']['truncated'] ?? null)
);
$assert(
    array() === array_values(array_filter($searchResult['diagnostics'] ?? array(), static fn (array $diagnostic): bool => 'runtime_form_declaration_declined' === ( $diagnostic['code'] ?? null ))),
    'the form runtime declaration is not declined'
);
$searchDeclaration = current(array_filter(
    $searchResult['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(),
    static fn (array $declaration): bool => 'forms' === ( $declaration['type'] ?? null )
));
$searchEntityTrigger = current(array_filter(
    is_array($searchDeclaration) ? ( $searchDeclaration['payload']['entities'][0]['controls'] ?? array() ) : array(),
    static fn (array $control): bool => 'listbox' === ( $control['aria_haspopup'] ?? null )
));
$assert(
    is_array($searchDeclaration) && is_array($searchEntityTrigger) && 4 === count($searchEntityTrigger['options'] ?? array())
        && 'Country name 0 region+90' === ( $searchEntityTrigger['options'][0]['label'] ?? null ),
    'the form is declared and the trigger keeps its panel options',
    json_encode($searchEntityTrigger)
);

// The same popup is recognized when its trigger states no popup role. The
// calendar of a date picker is popup chrome too: its buttons change the month
// and close the popup. The read-only input after it holds the value, so it is
// a field and not a spam trap, though it is aria-hidden and untabbable.
$controlLabels = static function (array $result): array {
    $declaration = current(array_filter(
        $result['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(),
        static fn (array $declaration): bool => 'forms' === ( $declaration['type'] ?? null )
    ));

    return array_map(
        static fn (array $control): string => (string) ( $control['label'] ?? '' ),
        is_array($declaration) ? ( $declaration['payload']['entities'][0]['controls'] ?? array() ) : array()
    );
};
$dateForm = static fn (string $panelControls, string $trigger = ' data-blocks-engine-capture-dialog-trigger="cal"'): string => '<main><form aria-label="Contact form"><label for="n">Name</label><input id="n" type="text" required><div>'
    . '<label for="d">Pickup date</label><button type="button" aria-haspopup="dialog" aria-expanded="false" aria-label="Open calendar"' . $trigger . '></button>'
    . '<div hidden role="dialog" id="cal" data-blocks-engine-capture-dialog-panel="cal">' . str_repeat('<div>', 17) . $panelControls . str_repeat('</div>', 17) . '</div>'
    . '<input id="d" type="text" readonly required tabindex="-1" aria-hidden="true" placeholder="Choose a date"></div><button type="submit">Send</button></form></main>';
$calendar = '<button type="button" aria-label="Previous month"></button><button type="button" aria-label="Next month"></button><div role="grid"><div role="gridcell">1</div></div>';

$unstated = $controlLabels($compile(str_replace('type="button" aria-haspopup="listbox"', 'type="button"', $search)));
$assert(
    array( 'Name', 'Select a country code', 'Phone', '' ) === $unstated,
    'a captured listbox panel is popup chrome when its trigger states no popup role',
    json_encode($unstated)
);
// An unverified capture binding is dropped from the trigger before conversion.
foreach ( array( 'bound' => $dateForm($calendar), 'unbound' => $dateForm($calendar, '') ) as $binding => $html ) {
    $dated = $controlLabels($compile($html));
    $assert(
        array( 'Name', 'Open calendar', 'Pickup date', '' ) === $dated,
        'the calendar of a ' . $binding . ' trigger adds no fields and the form keeps its date field',
        json_encode($dated)
    );
}

// A calendar that shows a month and fills the read-only input beside it is the
// source's own date control. Its script does not run, so the field becomes a
// date input: nothing opens the still calendar, and the visitor can answer.
$month = '<div role="grid"><button type="button" aria-label="Previous month"></button><button type="button" aria-label="Next month"></button>'
    . implode('', array_map(static fn (int $day): string => '<div role="gridcell" aria-label="May ' . $day . ', 2030"><div>' . $day . '</div></div>', range(1, 31))) . '</div>';
$fallbackControls = static fn (string $html): array => ( new HtmlTransformer() )->transform($html)->toArray()['fallbacks'][0]['controls'] ?? array();
$dateInput = 'id="d" type="text" readonly';
$wrappedTrigger = static fn (string $html): string => (string) preg_replace('~(<button type="button" aria-haspopup="dialog".*?</button>)~', '<span><span>$1</span></span>', $html);
foreach ( array(
    'bound'   => $dateForm($month),
    'unbound' => $dateForm($month, ''),
    'wrapped' => $wrappedTrigger($dateForm($month)),
) as $case => $html ) {
    $html = str_replace($dateInput, 'name="pickup" inputmode="none" ' . $dateInput, $html);
    $controls = $fallbackControls($html);
    $date = $controls[1] ?? array();
    $assert(
        3 === count($controls) && 'date' === ( $date['type'] ?? null ) && 'Pickup date' === ( $date['label'] ?? null ) && 'pickup' === ( $date['name'] ?? null )
            && true === ( $date['required'] ?? null ) && ! isset($date['readonly']) && 'Choose a date' === ( $date['placeholder'] ?? null ),
        'a ' . $case . ' calendar button and its read-only input become one date field',
        json_encode($controls)
    );
    $markup = ( new HtmlTransformer() )->transform($html)->toArray()['serialized_blocks'];
    $assert(
        1 === substr_count($markup, 'type="date"') && ! str_contains($markup, 'readonly') && ! str_contains($markup, 'inputmode') && ! str_contains($markup, 'Previous month'),
        'the ' . $case . ' date input can be filled and no copy of the calendar is left',
        $markup
    );
}

// Without proof of a single picked day the picker keeps its own controls.
foreach ( array(
    'other choices'         => $dateForm(str_replace('>31<', '>32<', $month)),
    'part of a month'       => $dateForm($calendar),
    'several days'          => $dateForm(str_replace('role="grid"', 'role="grid" aria-multiselectable="true"', $month)),
    'a day it cannot keep'  => str_replace($dateInput, $dateInput . ' value="May 3, 2030"', $dateForm($month)),
    'an input to type into' => str_replace(' readonly', '', str_replace(' tabindex="-1" aria-hidden="true"', '', $dateForm($month))),
) as $case => $html ) {
    $types = array_column($fallbackControls($html), 'type');
    $assert(array( 'text', 'button', 'text', 'submit' ) === $types, 'a picker with ' . $case . ' is not a date input', json_encode($types));
}

// A dialog that collects a value or submits keeps its controls, and the hidden
// input after it stays a trap.
$formControls = static function (string $html): int {
    $document = new DOMDocument();
    $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);

    return count(FormControlClassifier::controlElements($document->getElementsByTagName('form')->item(0)));
};
foreach ( array(
    'collects a value' => array( $dateForm($calendar . '<input type="text" name="note">'), 6 ),
    'submits'          => array( $dateForm('<button type="submit">Confirm</button>'), 4 ),
) as $case => [$html, $expected] ) {
    $assert($expected === $formControls($html), 'a captured dialog that ' . $case . ' keeps its controls', (string) $formControls($html));
}

if ( 0 < $failures ) {
    fwrite(STDERR, "form listbox option context FAILED: {$passes} passed, {$failures} failed\n");
    exit(1);
}
echo "form listbox option context passed: {$passes} assertions\n";
