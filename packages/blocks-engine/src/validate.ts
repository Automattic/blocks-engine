import { htmlViolations } from './sanitize.js';

export function scanForInjection(markup: string, allowBlockComments = false): string[] {
  const violations = htmlViolations(markup.replace(/<\?/g, '&lt;?'), allowBlockComments);
  return markup.includes('<?') ? ['raw PHP tag in markup (not allowed)', ...violations] : violations;
}

export function blockMarkupRoundtrips(
  markup: string,
): { ok: true } | { ok: false; reason: string } {
  if (!markup || !markup.trim()) {
    return { ok: false, reason: 'empty markup' };
  }

  const stack: string[] = [];
  const re = /<!--\s*(\/?)wp:([a-zA-Z0-9/_-]+)([^]*?)(\/)?\s*-->/g;
  let match: RegExpExecArray | null;
  while ((match = re.exec(markup)) !== null) {
    const isClose = match[1] === '/';
    const name = match[2];
    const isSelfClose = match[4] === '/';
    if (isSelfClose) continue;
    if (isClose) {
      const top = stack.pop();
      if (top !== name) {
        return {
          ok: false,
          reason: `mismatched block close: expected /wp:${top ?? '(empty)'}, got /wp:${name}`,
        };
      }
    } else {
      stack.push(name);
    }
  }
  if (stack.length > 0) {
    return { ok: false, reason: `unclosed blocks: ${stack.join(', ')}` };
  }
  return { ok: true };
}
