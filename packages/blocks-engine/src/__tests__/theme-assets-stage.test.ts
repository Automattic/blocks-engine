import { requestPinned } from '../theme/remote-asset-transport.js';
import { publicLookup, remoteResponse } from './helpers/remote-asset-response.js';
import { join } from 'node:path';

import { describe, expect, it, vi } from 'vitest';

import { assets, ingest, type StageCtx } from '../theme/index.js';

const fixtureRoot = join(import.meta.dirname, 'fixtures/site');
const googleCssUrl = 'https://fonts.googleapis.com/css2?family=Inter';
const gstaticFontUrl = 'https://fonts.gstatic.com/s/inter/v12/inter-latin.woff2';

function fixtureCtx(): StageCtx {
  const site = ingest(fixtureRoot);

  return {
    srcDir: fixtureRoot,
    site,
    themeMeta: {
      name: 'Fixture Theme',
      slug: 'fixture-theme',
    },
    warn() {},
  };
}

vi.mock('../theme/remote-asset-transport.js', () => ({ requestPinned: vi.fn() }));

const textResponse = (body: string) => remoteResponse(body, 'text/css');
const bytesResponse = (body: Uint8Array) => remoteResponse(body, 'font/woff2');

function routeFetch(routes: Record<string, () => ReturnType<typeof remoteResponse>>): {
  fetchMock: typeof requestPinned;
} {
  const fetchMock = vi.mocked(requestPinned).mockReset().mockImplementation(async (input) => {
    const url = String(input);
    const response = routes[url];
    if (!response) throw new Error(`Unexpected fetch: ${url}`);

    return response();
  });

  return { fetchMock };
}

describe('theme assets stage', () => {
  it('returns static inventory and no font CSS without opt-in', async () => {
    const result = await assets(fixtureCtx(), {});

    expect(result.inventory.assets).toEqual(
      expect.arrayContaining([
        expect.objectContaining({
          relPath: 'assets/logo.png',
        }),
      ])
    );
    expect(result.fontCss).toBe('');
  });

  it('self-hosts fixture Google fonts when opted in', async () => {
    const fontBytes = new TextEncoder().encode('wOF2');
    const googleCss = `
      @font-face {
        font-family: 'Inter';
        src: url('${gstaticFontUrl}') format('woff2');
        font-weight: 400;
        font-style: normal;
      }
    `;
    const { fetchMock } = routeFetch({
      [googleCssUrl]: () => textResponse(googleCss),
      [gstaticFontUrl]: () => bytesResponse(fontBytes),
    });

    const result = await assets(fixtureCtx(), { selfHostRemoteFonts: true, remoteAssetLookup: publicLookup });

    expect(fetchMock).toHaveBeenCalledTimes(2);
    expect(result.inventory.assets).toEqual(
      expect.arrayContaining([
        expect.objectContaining({
          relPath: 'assets/logo.png',
        }),
      ])
    );

    const fontAsset = result.inventory.assets.find((asset) =>
      asset.relPath.startsWith('assets/fonts/')
    );
    expect(fontAsset).toEqual(
      expect.objectContaining({
        bytes: fontBytes,
      })
    );
    expect(result.fontCss).toContain('assets/fonts/');
    expect(result.fontCss).not.toContain(gstaticFontUrl);
  });
});
