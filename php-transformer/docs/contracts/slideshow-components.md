# Captured slideshow materialization

`CapturedDialogProjector` consumes `carousel` components whose function is
`slideshow` before generic component/dialog projection. The source subtree is
replaced, not augmented: capture transforms, hidden states, selectors and
translated track geometry do not enter ordinary layout conversion. These
components never contribute generic dialog evidence.

Ordered frame slots become editable children of the existing authored-carousel.
Repeated asset references are retained. Explicit loop clones are discarded.
Media references must resolve to an included asset-evidence record whose path
exists in the package. A frame that recorded no media (a lazy image still
showing its placeholder) resolves each image by its own `src`, `data-src` or
`data-lazy-src` instead. Unresolved media is reported with a
`captured_slideshow_partial` warning naming the source slots (or frame IDs):
an image-only frame is omitted, and a frame with its own text keeps its text
without the unresolved image.
Sanitized frame text/captions remain editable and keep the source frame's
presentation: element classes, accessible names and inline declarations such as
author custom properties, so author CSS keyed on them still styles each slide.
Source media URLs, ids, data attributes and the slider runtime's inline paging
geometry (transforms, offsets, sizes, margins, display, visibility, opacity and
transitions) are not copied.
A frame can be recorded before the page's own scripts settle (for example, a
caption still carrying a load-time class that hides it until a reveal script
swaps it). When the frame's `slots` entry resolves to one element in the resting
page with the same element structure, the elements inside the frame take the
resting page's classes. The frame root keeps its own classes, which carry the
slider's per-frame state.
The rebuilt root keeps the source root's classes, because slider CSS can hide
the slides until their root carries a ready class. Its inline style, id and
other attributes are not copied.

Initial selection is read from `slideshow.initial`, never exploration `active`.
Recorded navigation enables arrows, dots, keyboard, swipe and timed autoplay.
An empty navigation inventory retains default arrows. Captured view counts are
width steps: the widest captured width not wider than the viewport applies, and
the narrowest capture covers smaller viewports. No uncaptured counts are invented.
The added block attributes have defaults preserving existing carousel output.

`test:slideshow-browser` uses the existing disposable WordPress editor harness
with the synthetic capture fixture, native image children, desktop next and
390px swipe assertions, and editor save/reopen validation. Docker is required.
