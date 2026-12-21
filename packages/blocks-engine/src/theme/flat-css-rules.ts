/** Scan brace-delimited runs for the carried-style heuristics. This is not a CSS parser. */
export function* cssBraceRuns(css: string): Generator<{ start: number; end: number }> {
  const braces = /[{}]/g;
  let start = 0;
  for (const brace of css.matchAll(braces)) {
    yield { start, end: brace.index };
    start = brace.index + 1;
  }
}

/** Visit leaf blocks in source order, with the same raw-brace rules as the flat scanners. */
export function* flatCssRules(css: string, skipLeadingAt = false): Generator<[string, string]> {
  let prelude: { start: number; end: number } | undefined;
  for (const run of cssBraceRuns(css)) {
    if (css[run.end] === '{') {
      let start = run.start;
      if (skipLeadingAt) {
        while (start < run.end && css[start] === '@') start++;
      }
      prelude = start < run.end ? { start, end: run.end } : undefined;
    } else {
      if (prelude) yield [css.slice(prelude.start, prelude.end), css.slice(run.start, run.end)];
      prelude = undefined;
    }
  }
}
