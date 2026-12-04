# Form Presentation Graph

## Diagnostic ownership

Unsupported selectors describe stylesheet limitations, not individual elements.
`unsupported_selector:<selector>` is deduplicated at graph level in the existing
`diagnostics` lists of both layout and presentation graphs. Element
`presentation.diagnostics` contains only element facts (such as value,
provenance or variant limits), never unsupported-selector reports. Graph
validators require unique diagnostic strings; the element validator rejects
stylesheet diagnostics. Existing presentation graph diagnostic bounds still
apply. Styles, provenance, variants and compiled blocks are unchanged.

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
limits (128 nodes, depth 16, 16 rules per node) still apply to CSS evidence;
`truncated` continues to signal exceeded analysis limits. The child count itself
is not capped by the graph node limit or the roughly 2,000-byte HTML excerpt.


`generic/computed-form-presentation/v2` is an optional `generic/forms/v1` payload member. It carries bounded source-CSS facts for controls, associated labels, and identified inline SVG descendants. It is not a provider recipe and never assigns visual semantics such as "globe" or "chevron".

Submit control metadata optionally exports `control_carrier_classes`, an ordered array of class-token strings: the registered `blocks-engine-control-…` marker, `blocks-engine-role-control`, and source subject classes. When author CSS is present, these classes register the submit in the same selector projection state as link buttons before CSS emission. Providers should copy the complete list onto both `core/buttons` and `core/button` wrappers; do not allocate replacement markers. The field is absent when no author CSS needs projection and on data-entry controls.

Control metadata in `generic/forms/v1` also carries source presentation hooks outside this graph. `description` is the resolved field helper text. When exactly one description element resolves, `description_classes` is its ordered list of class tokens (bounded to 16), for example `["sub", "hidden-util"]`; a resolved element without classes yields `[]`. With no resolved description or ambiguous candidates, the key is absent. Consumers can use these tokens to preserve visually hidden helper copy instead of rendering it visibly. Existing label hooks (`label_class` and button `label_classes`) are unchanged; unlike those space-separated strings, `description_classes` is a token array. This additive metadata does not change block output.

A button control's `text` is its accessible name: `aria-label`, then `title`, then its content. When an author names the button apart from what it paints (`<button aria-label="Request email updates">↗</button>`), the metadata also carries `visible_text`, the caption the source renders (text of `aria-hidden` glyphs included; hidden, visually hidden and nested-control subtrees excluded), and `accessible_name`, equal to `text`. Consumers render `visible_text` as the caption and keep `accessible_name` for assistive technology (`aria-label`). Both keys are absent when the caption is the name or the button paints no text, so consumers fall back to `text`. `label_classes` and `label_parts` describe the rendered caption.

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
  truncated: bool, limits: array{controls: 128, rules_per_role: 32}, diagnostics: list<string>
}
```

`visual_parts` contains only drawable SVG descendants that pass `SourceDom::isSafeInlineSvgMarkup()`. `source_selector` identifies the source descendant and `index` links it to the source control order. `label_side` records whether the SVG precedes or follows the control's first non-whitespace text node in document order, defaulting to `'before'` when there is no text. `source_css.state: 'unknown'` means no unconditional source-CSS facts were matched. Responsive facts can still be present in `variants`; consumers evaluate those conditions rather than treating an unknown base as missing presentation. Consumers must not infer a role or layout from SVG shape or order.

`required_marker` is emitted only for the existing explicit required marker identity: an `aria-hidden="true"` span containing one to four asterisks on a required control's associated label. It records the marker's own matched CSS and variants; when it inherits the label unchanged, it safely has empty `styles` and `provenance` rather than invented source facts. Existing v1 graphs remain valid. Graphs without visual parts or an explicit required marker retain the v1 envelope; graphs with either emit v2. This contract describes source appearance, not interaction-state semantics or provider destinations.

The unshipped v2 envelope also includes `visual_groups`. Each group records the source selector of the SVG parts' lowest common ancestor, a stable `id`, ordered `part_ids`, and `source_css` using the same base-fact shape as visual parts. Group responsive variants use `role: visual_group` and `group_id` rather than a control index. Consumers preserve those authored container facts independently of each SVG's intrinsic dimensions and keep provider visibility state outside that layout container.

## Form target map

Every presentation graph version may carry `target_map`, a provider-neutral map of the form's structural boxes. Roles name the form's structure, never a provider: a provider maps each role onto its own markup (for example, a row onto its field wrapper) and keeps those selectors on its side. Graphs without `target_map` remain valid.

```php
target_map: array{
  schema: 'generic/form-target-map/v1',
  targets: list<array{
    role: 'container'|'row'|'control_frame'|'submit',
    fields?: list<int>,  // container only: the control indexes it holds
    index?: int,         // every other role: the control index it belongs to
    tag: string,         // the source element's lowercase tag name
    classes: list<string>, // the source element's class tokens, at most 16
    styles: array<string,string>, provenance: list<Provenance>,
    variants: list<array{condition: Condition, styles: array<string,string>, provenance: list<Provenance>}>
  }>
}
```

- `container`: the form element, then each `<fieldset>` that holds controls, in document order.
- `row`: one per field at most. It is the field's outermost exclusive wrapper (an ancestor holding no other control) that holds the field's caption. An uncaptioned control's row is its outermost exclusive wrapper.
- `control_frame`: an exclusive wrapper below the caption level that boxes the control and any decoration, but not its caption. Frames are listed outermost first, and one field may have several.
- `submit`: the element that paints a submit control (`controls[index].type` is `submit`, or an image input).

A field's wrappers end below the nearest `<fieldset>`, which is always a container. A label is the field's caption, never a wrapper. A field whose caption sits outside every exclusive wrapper has frames but no row. Targets are ordered as containers, then for each field in control order its row, frames and submit. `styles`, `provenance` and `variants` are the element's own matched source cascade in this graph's shared property vocabulary. They are separate from the role-specific `controls`, `control_rows` and `control_containers` facts. A field has at most one `row` and one `submit`. The map is bounded to 512 targets, and each target to the graph's `limits.rules_per_role` variants; exceeding a bound marks the graph `truncated`.
