import { RemoteAssetFetcher } from '../theme/remote-asset-fetcher.js';
import { requestPinned } from '../theme/remote-asset-transport.js';
import { publicLookup, remoteResponse } from './helpers/remote-asset-response.js';
import { describe, expect, it, vi } from 'vitest';

import type { ParsedFontFace } from '../theme/font-faces.js';
import { selfHostFonts } from '../theme/fonts-network.js';

const googleCssUrl = 'https://fonts.googleapis.com/css2?family=Inter';
const gstaticFontUrl = 'https://fonts.gstatic.com/s/inter/v12/inter-latin.woff2';

vi.mock('../theme/remote-asset-transport.js', () => ({ requestPinned: vi.fn() }));

const textResponse = (body: string) => remoteResponse(body, 'text/css');
const bytesResponse = (body: Uint8Array) => remoteResponse(body, 'font/woff2');

function routeFetch(routes: Record<string, () => ReturnType<typeof remoteResponse>>): {
  fetchMock: typeof requestPinned;
  urls: string[];
} {
  const urls: string[] = [];
  const fetchMock = vi.mocked(requestPinned).mockReset().mockImplementation(async (input) => {
    const url = String(input);
    urls.push(url);

    const response = routes[url];
    if (!response) throw new Error(`Unexpected fetch: ${url}`);

    return response();
  });

  return { fetchMock, urls };
}

function throwingFetch(error: Error): {
  fetchMock: typeof requestPinned;
} {
  const fetchMock = vi.mocked(requestPinned).mockReset().mockImplementation(async () => {
    throw error;
  });

  return { fetchMock };
}

describe('selfHostFonts', () => {
  it('self-hosts Google CSS font files and localizes gstatic URLs', async () => {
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

    const result = await selfHostFonts([googleCssUrl], [], new RemoteAssetFetcher({}, publicLookup));

    expect(fetchMock).toHaveBeenCalledTimes(2);
    expect(result.warnings).toEqual([]);
    expect(result.assets).toHaveLength(1);

    const [asset] = result.assets;
    expect(asset.bytes).toEqual(fontBytes);
    expect(asset.relPath).toMatch(/^assets\/fonts\/[^/]+\.woff2$/);

    expect(result.localizedCss).toContain(asset.relPath);
    expect(result.localizedCss).not.toContain(gstaticFontUrl);
  });

  it.each([
    ['line break', 'Specimen\nSans', String.raw`Specimen\a Sans`],
    ['angle brackets', 'Specimen <Sans>', String.raw`Specimen \3c Sans\3e `],
    ['quote and backslash', 'Specimen "Sans"\\', String.raw`Specimen \"Sans\"\\`],
  ])('quotes a localized font family containing %s', async (_label, family, escaped) => {
    routeFetch({ [gstaticFontUrl]: () => bytesResponse(new Uint8Array([1, 2, 3])) });
    const result = await selfHostFonts(
      [],
      [{ family, src: gstaticFontUrl, format: 'woff2', weight: '400', style: 'normal' }],
      new RemoteAssetFetcher({}, publicLookup),
    );
    expect(result.localizedCss).toContain(`font-family: "${escaped}";`);
  });

  it('rejects SSRF and file font sources without fetching them', async () => {
    const metadataUrl = 'http://169.254.169.254/latest/meta-data/font.woff2';
    const fileUrl = 'file:///tmp/private-font.woff2';
    const parsed: ParsedFontFace[] = [
      {
        family: 'Blocked Metadata',
        src: metadataUrl,
        format: 'woff2',
        weight: '400',
        style: 'normal',
      },
      {
        family: 'Blocked File',
        src: fileUrl,
        format: 'woff2',
        weight: '400',
        style: 'normal',
      },
      {
        family: 'Blocked Mapped IPv6',
        src: 'http://[::ffff:7f00:1]/font.woff2',
        format: 'woff2',
        weight: '400',
        style: 'normal',
      },
    ];
    const fetchMock = vi.mocked(requestPinned).mockReset().mockImplementation(async () => {
      throw new Error('blocked URLs must not be fetched');
    });

    const result = await selfHostFonts([], parsed, new RemoteAssetFetcher({}, publicLookup));

    expect(fetchMock).not.toHaveBeenCalled();
    expect(result.assets).toEqual([]);
    expect(result.localizedCss).toContain(metadataUrl);
    expect(result.localizedCss).toContain(fileUrl);
    expect(result.localizedCss).toContain('http://[::ffff:7f00:1]/font.woff2');
    expect(result.warnings.join('\n')).toContain(metadataUrl);
    expect(result.warnings.join('\n')).toContain(fileUrl);
    expect(result.warnings.join('\n')).toContain('http://[::ffff:7f00:1]/font.woff2');
  });

  it.each(['CSS', 'font'])('checks DNS on a %s redirect before reading its body', async (kind) => {
    const target = 'https://assets.example.test./final';
    const transport = vi.mocked(requestPinned).mockReset().mockResolvedValueOnce(
      remoteResponse('', 'text/plain', 302, target)
    );
    const lookup = vi.fn(async (host: string) => host === 'assets.example.test'
      ? [{ address: '169.254.1.1', family: 4 }] : publicLookup());
    const result = await selfHostFonts(
      kind === 'CSS' ? [googleCssUrl] : [],
      kind === 'font' ? [{ family: 'Inter', src: gstaticFontUrl, format: 'woff2', weight: '400', style: 'normal' }] : [],
      new RemoteAssetFetcher({}, lookup)
    );
    expect(result.assets).toEqual([]);
    expect(result.warnings.join('\n')).toContain('non-public IP');
    expect(transport).toHaveBeenCalledTimes(1);
    expect(lookup).toHaveBeenLastCalledWith('assets.example.test');
  });

  it('resolves relative font URLs against the checked final CSS URL', async () => {
    const final = 'https://assets.example.test/fonts/sheet.css';
    const transport = vi.mocked(requestPinned).mockReset()
      .mockResolvedValueOnce(remoteResponse('', 'text/plain', 302, final))
      .mockResolvedValueOnce(textResponse("@font-face { font-family: Inter; src: url('inter.woff2'); }"))
      .mockResolvedValueOnce(bytesResponse(new TextEncoder().encode('wOF2')));
    const result = await selfHostFonts([googleCssUrl], [], new RemoteAssetFetcher({}, publicLookup));
    expect(String(transport.mock.calls[2][0])).toBe('https://assets.example.test/fonts/inter.woff2');
    expect(result.assets[0]?.relPath).toBe('assets/fonts/inter.woff2');
  });

  it('degrades offline fetch failures into warnings without throwing', async () => {
    const parsed: ParsedFontFace[] = [
      {
        family: 'Inter',
        src: gstaticFontUrl,
        format: 'woff2',
        weight: '400',
        style: 'normal',
      },
    ];
    const { fetchMock } = throwingFetch(new Error('offline'));

    const result = await selfHostFonts([], parsed, new RemoteAssetFetcher({}, publicLookup));

    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(result.assets).toEqual([]);
    expect(result.localizedCss).toContain(gstaticFontUrl);
    expect(result.localizedCss).toContain('font-family: "Inter"');
    expect(result.warnings.length).toBeGreaterThan(0);
    expect(result.warnings.join('\n')).toContain(gstaticFontUrl);
  });
});
