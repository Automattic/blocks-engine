import { requestPinned } from '../theme/remote-asset-transport.js';
import { publicLookup, remoteResponse } from './helpers/remote-asset-response.js';
import { mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { gzipSync } from 'node:zlib';

import { afterEach, describe, expect, it, vi } from 'vitest';

import {
  siteToTheme,
  collectRemoteImageAssets,
  DEFAULT_REMOTE_IMAGE_FETCH_CONFIG,
  fetchRemoteImage,
  type RemoteImageFetchConfig,
} from '../theme/index.js';
import type { SectionSpec, SectionSpecImage } from '../theme/section-spec.js';

const remoteHeroUrl = 'https://cdn.example.test/assets/hero.png';
const remoteHeroBytes = new Uint8Array([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]);

afterEach(() => {
  vi.mocked(requestPinned).mockReset();
});

async function withTempDir<T>(prefix: string, fn: (dir: string) => Promise<T> | T): Promise<T> {
  const dir = mkdtempSync(join(tmpdir(), prefix));
  try {
    return await fn(dir);
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
}

vi.mock('../theme/remote-asset-transport.js', () => ({ requestPinned: vi.fn() }));

const imageResponse = (bytes: Uint8Array, contentType = 'image/png') => remoteResponse(bytes, contentType);

function writeRemoteImagePage(dir: string, imgSrc: string): void {
  mkdirSync(dir, { recursive: true });
  writeFileSync(
    join(dir, 'index.html'),
    [
      '<!doctype html>',
      '<html><head><title>Fixture</title></head><body>',
      '<main><section>',
      '<h1>Remote image contract</h1>',
      '<p>Body copy.</p>',
      `<img src="${imgSrc}" alt="Remote hero" width="640" height="420">`,
      '</section></main>',
      '</body></html>',
    ].join(''),
    'utf8'
  );
}

function remoteImageSpec(url: string): SectionSpec {
  return {
    sectionIndex: 0,
    interactionModel: 'static',
    top: 0,
    height: 500,
    headings: ['Remote image contract'],
    bodyText: ['Body copy.'],
    buttonLabels: [],
    images: [sectionImage(url)],
    icons: [],
    backgroundBrightness: 1,
    backgroundColor: 'transparent',
    gradient: null,
    gradientSource: null,
    motionProfile: {
      motionClass: 'none',
      signals: [],
      animatedElements: 0,
    },
    dividerAbove: null,
    dividerBelow: null,
    layout: {
      containerWidth: 960,
      padding: '0',
      childLayout: 'stack',
      columnCount: 1,
      gap: '0',
    },
    sectionHtml: [
      '<section>',
      '<h1>Remote image contract</h1>',
      '<p>Body copy.</p>',
      `<img src="${url}" alt="Remote hero" width="640" height="420">`,
      '</section>',
    ].join(''),
  };
}

// Drop sectionHtml so preserve-dom declines and the native fallback runs, emitting
// the image-lost placeholder this no-fetch case pins.
function withoutSectionHtml(spec: SectionSpec): SectionSpec {
  const { sectionHtml: _omit, ...rest } = spec;
  return rest;
}

function sectionImage(url: string): SectionSpecImage {
  return {
    url,
    sourceUrl: url,
    alt: 'Remote hero',
    kind: 'img',
    width: 640,
    height: 420,
  };
}

function smallSafetyConfig(overrides: Partial<RemoteImageFetchConfig> = {}): RemoteImageFetchConfig {
  return {
    ...DEFAULT_REMOTE_IMAGE_FETCH_CONFIG,
    timeoutMs: 2_000,
    maxBytes: 8,
    ...overrides,
  };
}

describe('remote image carry contract', () => {
  it('uses the pinned transport to self-host a remote image and feed the native resolver', async () => {
    await withTempDir('blocks-engine-remote-img-carry-', async (siteDir) => {
      writeRemoteImagePage(siteDir, remoteHeroUrl);
      const fetchMock = vi.mocked(requestPinned).mockImplementation(async (input) => {
        if (String(input) !== remoteHeroUrl) throw new Error(`Unexpected fetch: ${String(input)}`);
        return imageResponse(remoteHeroBytes);
      });

      const result = await siteToTheme(siteDir, {
        outDir: join(siteDir, 'theme'),
        themeMeta: { slug: 'fixture-theme' },
        sections: {
          home: [remoteImageSpec(remoteHeroUrl)],
        },
        // Hermetic SSRF guard: resolve the test host to a public IP without real DNS.
        remoteAssetLookup: publicLookup,
      });

      const template = readFileSync(join(siteDir, 'theme', 'templates', 'front-page.html'), 'utf8');

      expect(fetchMock).toHaveBeenCalledTimes(1);
      expect(result.model.assets).toEqual(
        expect.arrayContaining([
          expect.objectContaining({
            relPath: 'assets/img/hero.png',
            sourcePath: join(siteDir, 'theme', 'assets/img/hero.png'),
          }),
        ])
      );
      expect(result.written).toEqual(expect.arrayContaining(['assets/img/hero.png']));
      expect(readFileSync(join(siteDir, 'theme', 'assets', 'img', 'hero.png'))).toEqual(Buffer.from(remoteHeroBytes));
      expect(template).toContain('<!-- wp:image ');
      expect(template).toContain('src="/wp-content/themes/fixture-theme/assets/img/hero.png"');
      expect(template).not.toContain('[image unavailable');
      expect(template).not.toContain(remoteHeroUrl);
    });
  });

  it('shares the request budget between images and font CSS in one build', async () => {
    await withTempDir('blocks-engine-remote-budget-', async (siteDir) => {
      writeRemoteImagePage(siteDir, remoteHeroUrl);
      const page = join(siteDir, 'index.html');
      writeFileSync(page, readFileSync(page, 'utf8').replace('</head>',
        '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter"></head>'));
      vi.mocked(requestPinned).mockResolvedValueOnce(imageResponse(remoteHeroBytes));
      const result = await siteToTheme(siteDir, {
        sections: { home: [remoteImageSpec(remoteHeroUrl)] },
        selfHostRemoteFonts: true,
        remoteAssetLookup: publicLookup,
        remoteAssetLimits: { maxRequests: 1 },
      });
      expect(requestPinned).toHaveBeenCalledTimes(1);
      expect(result.written).toContain('assets/img/hero.png');
      expect(result.warnings.join('\n')).toContain('remote fonts skipped: remote asset request budget');
    });
  });

  it('keeps placeholder behavior when the request budget is disabled', async () => {
    await withTempDir('blocks-engine-remote-img-no-fetch-', async (siteDir) => {
      writeRemoteImagePage(siteDir, remoteHeroUrl);

      const result = await siteToTheme(siteDir, {
        outDir: join(siteDir, 'theme'),
        themeMeta: { slug: 'fixture-theme' },
        remoteAssetLimits: { maxRequests: 0 },
        sections: {
          home: [withoutSectionHtml(remoteImageSpec(remoteHeroUrl))],
        },
      });

      const template = result.model.templates['front-page.html'];

      expect(template).toContain('[image unavailable');
      expect(template).not.toContain(remoteHeroUrl);
      expect(result.model.assets.map((asset) => asset.relPath)).not.toContain('assets/img/hero.png');
    });
  });

  it('degrades network errors without writing a remote image asset', async () => {
    const fetchMock = vi.mocked(requestPinned).mockImplementation(async () => {
      throw new Error('offline');
    });

    const result = await fetchRemoteImage(remoteHeroUrl, {
      remoteAssetLookup: publicLookup,
      config: smallSafetyConfig(),
    });

    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(result.ok).toBe(false);
    expect(result).not.toHaveProperty('bytes');
    expect(result.warning).toContain('offline');
  });

  it('rejects oversized image responses without returning partial bytes', async () => {
    const fetchMock = vi.mocked(requestPinned).mockImplementation(async () => imageResponse(new Uint8Array([1, 2, 3, 4])));

    const result = await fetchRemoteImage(remoteHeroUrl, {
      remoteAssetLookup: publicLookup,
      config: smallSafetyConfig({ maxBytes: 3 }),
    });

    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(result.ok).toBe(false);
    expect(result).not.toHaveProperty('bytes');
    expect(result.warning).toMatch(/max bytes|too large|oversize/i);
  });

  it.each([8, 3])('enforces a %d-byte budget on decoded content', async (maxTotalBytes) => {
    const response = imageResponse(gzipSync(remoteHeroBytes));
    response.headers['content-encoding'] = 'gzip';
    vi.mocked(requestPinned).mockResolvedValueOnce(response);
    const result = await fetchRemoteImage(remoteHeroUrl, {
      remoteAssetLookup: publicLookup, remoteAssetLimits: { maxTotalBytes },
    });
    if (maxTotalBytes >= remoteHeroBytes.length) expect(result).toMatchObject({ ok: true, bytes: remoteHeroBytes });
    else expect(result).toMatchObject({ ok: false, warning: expect.stringContaining('byte budget') });
  });

  it('rejects non-image content-types without returning bytes', async () => {
    const fetchMock = vi.mocked(requestPinned).mockImplementation(async () => imageResponse(new Uint8Array([1, 2, 3]), 'text/plain'));

    const result = await fetchRemoteImage(remoteHeroUrl, {
      remoteAssetLookup: publicLookup,
      config: smallSafetyConfig(),
    });

    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(result.ok).toBe(false);
    expect(result).not.toHaveProperty('bytes');
    expect(result.warning).toMatch(/content-type|image/i);
  });

  it('rejects non-http schemes before fetch', async () => {
    const fetchMock = vi.mocked(requestPinned).mockImplementation(async () => imageResponse(new Uint8Array([1, 2, 3])));

    for (const url of [
      'file:///tmp/private.png',
      'data:image/png;base64,AA==',
      'ftp://cdn.example.test/hero.png',
    ]) {
      const result = await fetchRemoteImage(url, {
        remoteAssetLookup: publicLookup,
        config: smallSafetyConfig(),
      });
      expect(result.ok).toBe(false);
      expect(result).not.toHaveProperty('bytes');
    }

    expect(fetchMock).not.toHaveBeenCalled();
  });

  it('times out remote image requests and degrades without bytes', async () => {
    const fetchMock = vi.mocked(requestPinned).mockImplementation(async (_url, _address, signal) =>
      new Promise((_resolve, reject) => signal.addEventListener('abort', () => reject(signal.reason)))
    );
    const result = await fetchRemoteImage(remoteHeroUrl, {
      remoteAssetLookup: publicLookup,
      config: smallSafetyConfig({ timeoutMs: 250 }),
    });

    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(result.ok).toBe(false);
    expect(result).not.toHaveProperty('bytes');
    expect(result.warning).toMatch(/abort|timeout/i);
  });

  it('refuses to self-host SVG responses (stored-XSS vector)', async () => {
    vi.mocked(requestPinned).mockImplementation(async () =>
      imageResponse(new Uint8Array([0x3c, 0x73, 0x76, 0x67]), 'image/svg+xml')
    );

    const result = await fetchRemoteImage(remoteHeroUrl, {
      remoteAssetLookup: publicLookup,
      config: smallSafetyConfig({ maxBytes: 1024 }),
    });

    expect(result.ok).toBe(false);
    expect(result).not.toHaveProperty('bytes');
    expect(result.warning).toMatch(/content-type|image/i);
  });

  it('re-validates redirect hops and blocks a redirect to an internal IP without fetching it', async () => {
    const internalUrl = 'http://169.254.1.1/image.png';
    const fetchMock = vi.mocked(requestPinned).mockImplementation(async (input) => {
      if (String(input) === remoteHeroUrl) {
        return remoteResponse('', 'text/plain', 302, internalUrl);
      }
      return imageResponse(new Uint8Array([1, 2, 3]));
    });

    const result = await fetchRemoteImage(remoteHeroUrl, {
      remoteAssetLookup: publicLookup,
      config: smallSafetyConfig({ maxBytes: 1024 }),
    });

    expect(result.ok).toBe(false);
    expect(result).not.toHaveProperty('bytes');
    expect(fetchMock).toHaveBeenCalledTimes(1);
  });

  it('follows a redirect to another public image and self-hosts it', async () => {
    const finalUrl = 'https://cdn2.example.test/assets/hero-final.png';
    const fetchMock = vi.mocked(requestPinned).mockImplementation(async (input) => {
      if (String(input) === remoteHeroUrl) {
        return remoteResponse('', 'text/plain', 302, finalUrl);
      }
      return imageResponse(remoteHeroBytes);
    });

    const result = await fetchRemoteImage(remoteHeroUrl, {
      remoteAssetLookup: publicLookup,
      config: smallSafetyConfig({ maxBytes: 1024 }),
    });

    expect(result.ok).toBe(true);
    expect(fetchMock).toHaveBeenCalledTimes(2);
  });

  it('rejects a mixed DNS answer before connecting', async () => {
    const result = await fetchRemoteImage(remoteHeroUrl, {
      remoteAssetLookup: async () => [...await publicLookup(), { address: '10.0.0.7', family: 4 }],
    });
    expect(result.warning).toContain('non-public IP');
    expect(requestPinned).not.toHaveBeenCalled();
  });

  it.each([
    ['NAT64', '64:ff9b::7f00:1'],
    ['local NAT64', '64:ff9b:1::a00:1'],
    ['6to4', '2002:a00:1::'],
    ['Teredo', '2001::a00:1'],
    ['compatible', '::a00:1'],
    ['translated', '::ffff:0:a00:1'],
    ['mapped', '::ffff:a9fe:1'],
    ['site-local', 'fec0::1'],
    ['documentation', '2001:db8::1'],
    ['discard', '100::1'],
    ['benchmarking IPv4', '198.18.0.1'],
    ['protocol-assignment IPv4', '192.0.0.1'],
  ])('rejects %s literals and DNS answers on the initial request and redirect', async (_rule, address) => {
    const family = address.includes(':') ? 6 : 4;
    const literal = `http://${family === 6 ? `[${address}]` : address}/image.png`;
    const dns = 'https://blocked.example.test/image.png';
    const remoteAssetLookup = async (host: string) => host === 'blocked.example.test'
      ? [{ address, family }] : publicLookup();
    for (const target of [literal, dns]) {
      vi.mocked(requestPinned).mockReset();
      expect((await fetchRemoteImage(target, { remoteAssetLookup })).ok).toBe(false);
      expect(requestPinned).not.toHaveBeenCalled();
      vi.mocked(requestPinned).mockResolvedValueOnce(remoteResponse('', 'text/plain', 302, target));
      expect((await fetchRemoteImage(remoteHeroUrl, { remoteAssetLookup })).ok).toBe(false);
      expect(requestPinned).toHaveBeenCalledTimes(1);
    }
  });

  it.each([
    ['request budget', { maxRequests: 2 }, 2, 2],
    ['byte budget', { maxTotalBytes: 12 }, 2, 1],
    ['host failure limit', { maxFailuresPerHost: 2 }, 2, 0],
  ] as const)('bounds collection by %s', async (reason, remoteAssetLimits, attempts, retained) => {
    vi.mocked(requestPinned).mockImplementation(async () => reason === 'host failure limit'
      ? remoteResponse('', 'text/plain', 503) : imageResponse(remoteHeroBytes));
    const html = Array.from({ length: 40 }, (_, i) => `<img src="${remoteHeroUrl}?i=${i}">`).join('');
    const result = await collectRemoteImageAssets([{ slug: 'home', html }], {
      remoteAssetLimits, remoteAssetLookup: publicLookup,
    });
    expect(requestPinned).toHaveBeenCalledTimes(attempts);
    expect(result.assets).toHaveLength(retained);
    expect(result.warnings.join('\n')).toContain(reason);
    expect(result.warnings.length).toBeLessThanOrEqual(3);
  });

  it('ends collection at the deadline even if DNS never completes', async () => {
    const remoteAssetLookup = vi.fn(() => new Promise<never>(() => {}));
    const result = await collectRemoteImageAssets([{
      slug: 'home', html: Array.from({ length: 40 }, (_, i) => `<img src="${remoteHeroUrl}?i=${i}">`).join(''),
    }], { remoteAssetLookup, remoteAssetLimits: { deadlineMs: 25 } });
    expect(result.assets).toEqual([]);
    expect(result.warnings.join('\n')).toContain('deadline');
    expect(remoteAssetLookup).toHaveBeenCalledTimes(1);
    expect(requestPinned).not.toHaveBeenCalled();
  });
});
