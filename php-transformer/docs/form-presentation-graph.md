# Form Presentation Graph

## Diagnostic ownership

Unsupported selectors describe stylesheet limitations, not individual elements.
`unsupported_selector:<selector>` is deduplicated at graph level in the existing
`diagnostics` lists of both layout and presentation graphs. Element
`presentation.diagnostics` contains only element facts (such as value,
provenance or variant limits), never unsupported-selector reports. Graph
validators require unique diagnostic strings; the element validator rejects
stylesheet diagnostics. Existing presentation graph diagnostic bounds still
apply. Diagnostic deduplication does not change styles, provenance, variants
or compiled blocks.

The presentation graph also states what those selectors set, in an optional
`unsupported_rules` list next to `diagnostics`:

```json
"diagnostics": ["unsupported_selector:.action:hover"],
"unsupported_rules": [
  { "selector": ".action:hover", "properties": ["background", "border-color"] }
]
```

- `selector` is the text after `unsupported_selector:` in one diagnostic.
- `properties` is the sorted union of the property names authored under that
  selector, across all its rules and conditions. Shorthands are not expanded
  and names the graph does not otherwise report are included. `all` can change
  any property except custom properties, and a custom property can change any
  value that reads it.
- A diagnostic without a row means the properties are not known (for example,
  more than 64 of them), not that none are set. The list is omitted when it
  would be empty.

## Native button chrome

For a native `<button>` or `<input type="button|submit|reset">` with no author
fill, the base `control.styles` can carry `background_color: buttonface` and
the user-agent paint for the author-unstated border, radius and text
properties also guarded on standalone buttons: `border_style: outset`,
`border_width: 2px`, `border_color: buttonborder`, `border_radius: 0px` and
`color: buttontext`. These are values, never `revert`: a provider can save the
control as a `<button>` on the front end and as a RichText `<div>` in the
editor, and `revert` resolves to the saved element's own user-agent rule (no
border and an inherited color on a `<div>`). They are browser defaults, not
author provenance or responsive variants. The graph does not add chrome when the author controls
the fill, including at a breakpoint or in a projected interaction state.

## Companion layout graph: direct child counts

`generic/computed-layout-graph/v3` container nodes optionally carry
`in_flow_children: int` (non-negative). It counts direct element children,
excluding resolved base `display:none` and `position:absolute|fixed` boxes,
plus non-whitespace direct text runs (anonymous flex items). Non-authored
controls and honeypot-owned copy containers excluded by existing form projection
are excluded here too. It uses the
layout graph's existing bounded source-CSS cascade, not browser geometry;
conditional variants do not change this base count. Control nodes do not
carry it, and graphs omitting it remain valid.

The count includes siblings omitted from the control topology and is independent
of emitted-node `order` and the fallback HTML excerpt limit. Existing graph
limits (512 nodes, depth 16, 96 rules per node) still apply to CSS evidence;
`truncated` continues to signal exceeded analysis limits. The child count itself
is not capped by the graph node limit or the roughly 2,000-byte HTML excerpt.


Container nodes also optionally carry `foreign_content`, a list of what the
wrapper holds besides data-entry controls, at any depth: `copy`, `label`,
`link`, `button` and `select`, each at most once. An empty list proves that the
wrapper holds only controls and content-free decoration. Text inside a label,
link, button or select counts as that element, not as `copy`. A control's
captured option list that rests hidden is not counted. The fact is measured on
the whole source form, so it does not depend on the fallback HTML excerpt limit.
Consumers should read it instead of parsing that excerpt. Graphs omitting it
remain valid.

`generic/computed-form-presentation/v2` is an optional `generic/forms/v1` payload member. It carries bounded source-CSS facts for controls, associated labels, and identified inline SVG descendants. It is not a provider recipe and never assigns visual semantics such as "globe" or "chevron".

Submit control metadata optionally exports `control_carrier_classes`, an ordered array of class-token strings: the registered `blocks-engine-control-…` marker, `blocks-engine-role-control`, and source subject classes. When author CSS is present, these classes register the submit in the same selector projection state as link buttons before CSS emission. Providers should copy the complete list onto both `core/buttons` and `core/button` wrappers; do not allocate replacement markers. The field is absent when no author CSS needs projection and on data-entry controls.

Control metadata in `generic/forms/v1` also carries source presentation hooks outside this graph. `description` is the resolved field helper text. When exactly one description element resolves, `description_classes` is its ordered list of class tokens (bounded to 16), for example `["sub", "hidden-util"]`; a resolved element without classes yields `[]`. With no resolved description or ambiguous candidates, the key is absent. Consumers can use these tokens to preserve visually hidden helper copy instead of rendering it visibly. Existing label hooks (`label_class` and button `label_classes`) are unchanged; unlike those space-separated strings, `description_classes` is a token array. This additive metadata does not change block output.

A button control's `text` is its accessible name: `aria-label`, then `title`, then its content. When an author names the button apart from what it paints (`<button aria-label="Request email updates">↗</button>`), the metadata also carries `visible_text`, the caption the source renders (text of `aria-hidden` glyphs included; hidden, visually hidden and nested-control subtrees excluded), and `accessible_name`, equal to `text`. Consumers render `visible_text` as the caption and keep `accessible_name` for assistive technology (`aria-label`). A `<button>` whose children paint no text (`<button aria-label="Join newsletter"><svg aria-hidden="true">…</svg></button>`) publishes `visible_text: ""`: consumers render the icon alone, not the name. Both keys are absent when the caption is the name, and on an `<input>` button, which paints its value; consumers then fall back to `text`. `label_classes` and `label_parts` describe the rendered caption. `label_parts` lists two to eight sibling inline text elements in source order, each with its `classes`, `text` and optional `marker`. A part that is not a `<span>` also carries its element name as `tag` (`b`, `code`, `em`, `i`, `mark`, `s`, `small`, `strong`, `sub`, `sup` or `u`); without `tag` it is a `<span>`. Consumers render each part as that element, because author rules can address it by tag name.

```php
array{
  schema: 'generic/computed-form-presentation/v2',
  basis: 'source_css_cascade',
  controls: list<array{index: int, control?: Role, label?: Role, required_marker?: Role}>,
  visual_parts: list<array{
    id: 'control-{control order}-svg-{descendant order}', index: int,
    kind: 'inline_svg', label_side: 'before'|'after', source_selector: string, markup: safe-svg,
    intrinsic_size?: array{width: positive-int, height: positive-int},
    source_css: array{state: 'known', styles: array<string,string>, provenance: list<Provenance>}|array{state: 'unknown'}
  }>,
  variants: list<array{index: int, role: 'control'|'label'|'required_marker'|'visual_part', part_id?: string, condition: Condition, style_patch: array<string,string>, precedence: array<string,array>, provenance: list<Provenance>}>,
  truncated: bool, limits: array{controls: 128, rules_per_role: 32}, diagnostics: list<string>,
  unsupported_rules?: list<array{selector: string, properties: list<string>}>
}
```

`visual_parts` contains only drawable SVG descendants that pass `SourceDom::isSafeInlineSvgMarkup()`. `source_selector` identifies the source descendant and `index` links it to the source control order. `label_side` records whether the SVG precedes or follows the control's first non-whitespace text node in document order, defaulting to `'before'` when there is no text. `source_css.state: 'unknown'` means no unconditional source-CSS facts were matched. Responsive facts can still be present in `variants`; consumers evaluate those conditions rather than treating an unknown base as missing presentation. Consumers must not infer a role or layout from SVG shape or order.

A purchase region's `control_rows` entry with `flow: stacked` also reports the vertical space around each member as `margin_top` and `margin_bottom` in pixels, with `control_row_item` variants where a media condition changes it. The space is the sum of the margins on the member and on the wrappers between it and its controls. Margins that collapse in the source are already collapsed, so a provider that prints its own markup adds one member's `margin_bottom` to the next member's `margin_top`. Wrapper padding is not included. A side whose margin cannot be resolved to pixels is left out.

A radio or checkbox control role (and its `control` variants) may also report the paint-visibility facts of the input's own element: `opacity`, `visibility`, `clip`, and `clip_path`. A source that hides the native dot or box this way and lets its label paint the choice (a star rating, a styled consent box) is reported as such, next to the label role's carried typography and the group's `control_rows` entry. No other role or control type carries these facts, except `opacity` and `visibility` below.

A label or required-marker role (and its variants) may also report `visibility`. A source can keep a field's label in the layout but hide it (`height:0; visibility:hidden`) when the control is named by its placeholder or `aria-label`; the marker inside that label inherits the hidden paint unless it declares its own `visibility`. A provider that carries the fact keeps the label and its marker unpainted and out of the accessibility tree, as in the source, without changing the label's box. It may report `opacity` the same way; for a label, the `opacity` of the text carrier inside it wins, as its typography does. A label that wraps its control mutes the control as well, so its own `opacity` belongs to the field box and is not reported here.

A formless purchase region can show its quantity as text between two stepper buttons. The text directly before that stepper is the readout's caption, and its own styles are the readout's `label` role. So is the visible legend of a fieldset whose only field is a native quantity input: the control then reports the legend as its visible `label`, with the marker in `required_text`. When the caption shares a row with the stepper, a v2 or later graph also carries the optional `label_rows`:

```php
label_rows?: list<array{index: int, source_selector: string, styles: array<string,string>, provenance: list<Provenance>, flow?: 'inline'}>
```

- `index` is the readout's control index. `styles` holds the shared row's `display`, `flex_direction`, `flex_wrap`, `gap`, `column_gap`, `grid_template_columns`, `align_items` and `justify_content`.
- `flow: 'inline'` marks a plain block container whose caption and stepper share a text line, so it has no gap.
- A row can be shared under one condition only. Its `label_row` variants carry the changes, and consumers evaluate them with the base styles before placing the caption.
- The key is absent when the caption is above the stepper (a legend always is), is out of flow (visually hidden), or does not exist.

When such a choice input hides its own paint and its next element sibling is a text-free visual proxy with a size (`width`, `height`, `min-width` or `min-height`), the row also carries a `control_proxy` role. That role holds the resolved box the proxy draws in the input's place: size, border, radius, background, margin, `flex`, `box-sizing` and `color`, with provenance. A provider can draw its own native input as that box (for example with `appearance: none`) and needs no source CSS.

The proxy's `input:checked + proxy` and `input:checked ~ proxy` rules are reported as one `control_proxy` variant with the condition `{"kind": "state", "state": "checked"}`. Its `style_patch` holds only the properties a checked rule wins in the proxy's own cascade. Its specificity counts `:checked` as a pseudo-class, so a stronger base declaration (for example `!important`) still wins. A `control_proxy` variant requires a row that reports the proxy. A graph that reports a proxy uses the v2 envelope or later.

A label wrapping a radio or checkbox can also carry one `label` variant with the same checked condition. `label:has(:checked)` and `label:has(input:checked)` match a wrapped descendant; `label:has(> input:checked)` requires a direct child. These selectors can be scoped, for example with `.choices label:has(:checked)`. The patch reports only checked declarations that win on the label and change its resting value, with precedence and provenance. `box_shadow` is supported in this patch without adding it to resting styles. No other roles accept the checked condition.

When the proxy's only element child is a drawable inline SVG (a checkmark), the `control_proxy` role also carries a `glyph`:

```json
"glyph": {
  "markup": "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"14\" height=\"14\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\">…</svg>",
  "width": "14px", "height": "14px",
  "rest": { "visible": false, "color": "#0000" },
  "checked": { "visible": true, "color": "#121210" }
}
```

- `markup` is the SVG rebuilt by the passive SVG sanitizer as a standalone image document. It has the SVG namespace, no scripts or external references, and is at most 4 KiB.
- `width` and `height` are the SVG's own CSS size, or its `width`/`height` attributes in px.
- `rest` and `checked` say whether the glyph shows in each state. A glyph is hidden when its own resolved paint hides it (`opacity:0`, `visibility:hidden`, a clip, or `display:none`, including `input:checked + proxy svg` rules). A `currentColor` glyph is also hidden when the proxy's colour in that state is transparent.
- A `currentColor` glyph keeps that keyword in `markup` and reports each state's resolved proxy colour as `color`. A glyph without `currentColor` reports no colour.

No glyph is reported if a `currentColor` glyph's colour is inherited and unknown, or if the glyph is visible in neither state. A provider paints the glyph, for example as a centred `background-image`, in the states where it is visible.

`required_marker` is emitted only for the existing explicit required marker identity: an `aria-hidden="true"` span containing one to four asterisks on a required control's associated label. It records the marker's own matched CSS and variants; when it inherits the label unchanged, it safely has empty `styles` and `provenance` rather than invented source facts. Existing v1 graphs remain valid. Graphs without visual parts or an explicit required marker retain the v1 envelope; graphs with either emit v2. This contract describes source appearance, not interaction-state semantics or provider destinations.

The unshipped v2 envelope also includes `visual_groups`. Each group records the source selector of the SVG parts' lowest common ancestor, a stable `id`, ordered `part_ids`, and `source_css` using the same base-fact shape as visual parts. Group responsive variants use `role: visual_group` and `group_id` rather than a control index. Consumers preserve those authored container facts independently of each SVG's intrinsic dimensions and keep provider visibility state outside that layout container.
