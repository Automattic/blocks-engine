import { escapeHtmlText } from './escape.js';
import { serializeBlockAttrs } from './serialize.js';

type EmbedType = 'video' | 'rich';

interface ProviderDef {
  slug: string;
  type: EmbedType;
  match: RegExp;
}

const PROVIDERS: ProviderDef[] = [
  { slug: 'youtube', type: 'video', match: /youtube\.com|youtu\.be/i },
  { slug: 'vimeo', type: 'video', match: /vimeo\.com/i },
  { slug: 'dailymotion', type: 'video', match: /dailymotion\.com|dai\.ly/i },
  { slug: 'twitter', type: 'rich', match: /twitter\.com|x\.com/i },
  { slug: 'instagram', type: 'rich', match: /instagram\.com/i },
  { slug: 'facebook', type: 'rich', match: /facebook\.com|fb\.watch/i },
  { slug: 'tiktok', type: 'rich', match: /tiktok\.com/i },
  { slug: 'soundcloud', type: 'rich', match: /soundcloud\.com/i },
  { slug: 'spotify', type: 'rich', match: /spotify\.com/i },
];

function providerDef(url: string): ProviderDef | null {
  for (const provider of PROVIDERS) {
    if (provider.match.test(url)) return provider;
  }
  return null;
}

/** Identify the oEmbed provider slug for a URL, or null when unrecognised. */
export function guessEmbedProvider(url: string): string | null {
  return providerDef(url)?.slug ?? null;
}

export function buildEmbedBlock(url: string): string {
  const def = providerDef(url);
  const isVideo = def?.type === 'video';

  const attrs = serializeBlockAttrs({
    url,
    ...(def && { type: def.type, providerNameSlug: def.slug }),
    responsive: true,
  });

  const providerClasses = def ? ` is-type-${def.type} is-provider-${def.slug} wp-block-embed-${def.slug}` : '';
  const aspectClasses = isVideo ? ' wp-embed-aspect-16-9 wp-has-aspect-ratio' : '';

  return (
    `<!-- wp:embed ${attrs} -->\n` +
    `<figure class="wp-block-embed${providerClasses}${aspectClasses}">` +
    `<div class="wp-block-embed__wrapper">\n${escapeHtmlText(url)}\n</div></figure>\n` +
    `<!-- /wp:embed -->`
  );
}
