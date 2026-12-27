# Position and selector restatement

Refs #7471. Implements the conservative relative-position and selector cases of #7521.

A relative wrapper can move onto an unpositioned child when
expanding the child's border box by the wrapper padding exactly reproduces the
wrapper box at every viewport. Descendant position evidence is required. Absolute,
fixed and sticky wrapper positioning remains unproven. Child position declarations
still contest the transfer. Missing evidence retains wrappers. A nonzero offset
moves with the position onto a child that no rule, at any width, offsets or
positions other than `static` or `relative`.

A wrapper's own `width` or `height` moves onto a block-level child that fills it
with `100%`: the child's `100%` is excluded and the wrapper's size takes its
place. The two border boxes must coincide at every viewport, and no rule may give
the child another size on that axis, a margin along it, a ratio, or an
out-of-flow or inline box. `restated-wrapper-fold-positioned-size.php` covers both.

The child may be any block-level box: block, flow-root, flex or grid. One that
clips takes the position only when no absolute box escapes it to the wrapper. An
unobserved descendant is no obstacle when an observed positioned element encloses
it below the child, because its containing block is there.

A `transform-origin` moves onto a child that nothing transforms or animates, in
the evidence or in any rule that reaches it. An anonymous wrapper whose only
attribute is `style="width: 100%; height: 100%"` leaves with those sizes when it
only repeats its block parent's content box to a taller child, as between a
scroll container and its content; see `BoxTreeWrapperEvidence::isPassThroughFrame()`
for the conditions. `restated-wrapper-fold-app-frame.php` covers these three and
the wrappers that stay.

An empty overlay beside the child is no second child when the capture shows it
unseen: absolute, paint-free, `pointer-events: none`, in a positioned parent that
clips both axes. It emits no block either, as long as no rule at any width lets
it paint or catch a pointer and nothing names or refers to it. A `transition`
moves when it names its properties and no rule of the child sets one; `all` and
inherited properties stay. A `hidden` clip moves only when a box below repeats
it on the same box. For a lone image that already declares the same clip on
both axes, a potential neighbour selector is not by itself a refusal: the fold
still has to preserve selector matching. `redundant-image-clip-wrapper-fold.php`
covers these cases and the wrappers that stay.

An otherwise neutral flex row around one fixed-size item can fold when the
item fills its box at every captured viewport. The declaration proof rejects
alternate sizes and layout modes. The surviving block uses `flow-root` to
retain the formatting context the flex item had.

Trailing pseudo-elements are matched on their originating element; declarations
style the generated box, not the host. A generated box already styled separately
on the child refuses transfer to avoid merging two generated boxes.

Dynamic predicates are checked satisfied and unsatisfied. This supports one dynamic
predicate per selector, including an ancestor predicate. Multiple independent
predicates remain unverified rather than assuming their states are correlated.
Vendor placeholder pseudo-elements use the same originating-element proof.

Inset geometry refusals now distinguish child paint, child margins, child padding,
formatting contexts, missing evidence, and unexplained expanded-box differences.
Percentage declarations on the child still refuse in the declaration proof: their
containing block changes. No new painted-child inset subclass is claimed safe.

## Corpus evidence available in this environment

The existing `~/cal/wd3` logs are **baseline**, not post-change imports. Their
sdnunca top three refusal groups are geometry_not_neutral (101),
unrestatable_wrapper_attribute (62), and wrapper_is_not_div (52). They must not
be presented as post-change results. Real post-change imports and visual A/Bs
were not run here; no sdnunca reduction or eight-site visual parity is claimed.
The new relative-position and pseudo-element rules are generic, but their
sdnunca applicability remains unmeasured.

Targeted regression: `php tests/contract/restated-wrapper-fold.php`.
Full Composer verification is delegated to Homeboy.
