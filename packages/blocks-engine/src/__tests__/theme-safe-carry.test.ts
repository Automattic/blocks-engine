import * as fs from 'node:fs';
import { existsSync, mkdirSync, mkdtempSync, rmSync, symlinkSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, win32 } from 'node:path';
import { describe, expect, it, vi } from 'vitest';
import { assets, collectHtmlImages, collectRemoteImageAssets, collectSourceAssets, foundation, ingest, localizeCssImages, siteToTheme, writeTheme } from '../theme/index.js';

import { selfHostFonts } from '../theme/fonts-network.js';
import { RemoteAssetFetcher } from '../theme/remote-asset-fetcher.js';
import { requestPinned } from '../theme/remote-asset-transport.js';
import { publicLookup, remoteResponse } from './helpers/remote-asset-response.js';

vi.mock('../theme/remote-asset-transport.js', () => ({ requestPinned: vi.fn() }));

vi.mock('node:fs', async (original) => {
  const fs = await original<typeof import('node:fs')>();
  return { ...fs, lstatSync: vi.fn(fs.lstatSync), realpathSync: vi.fn(fs.realpathSync), readFileSync: vi.fn(fs.readFileSync) };
});

const png = Uint8Array.of(0x89, 0x50, 0x4e, 0x47, 13, 10, 26, 10);
const model = { styleCss: '', themeJson: { version: 3 }, templates: {}, parts: {}, patterns: {}, assets: [] };

async function withSite<T>(run: (root: string, parent: string) => T | Promise<T>): Promise<T> {
  const parent = mkdtempSync(join(tmpdir(), 'safe-carry-'));
  const root = join(parent, 'source');
  mkdirSync(root);
  writeFileSync(join(root, 'index.html'), '<main><p>Home</p></main>');
  try { return await run(root, parent); }
  finally { rmSync(parent, { recursive: true, force: true }); }
}

const foreign = win32.join('\\\\example.test\\share', 'outside.css');

describe('safe theme carrying', () => {
  it.each(['../outside', '%2e%2e/outside', '..\\outside', 'sub/..\\..\\outside', 'D:outside', foreign.slice(0, -4), '%5c%5cexample.test%5cshare%5coutside', 'outside\0'])('skips unsafe local references: %s', (path) => withSite((root, parent) => {
    writeFileSync(join(parent, 'outside.css'), '.outside-marker{}');
    writeFileSync(join(parent, 'outside.js'), 'outsideMarker();');
    writeFileSync(join(parent, 'outside.png'), png);
    const html = `<link rel="stylesheet" href="${path}.css"><script src="${path}.js"></script><img src="${path}.png">`;
    const result = collectSourceAssets(root, [{ relPath: 'index.html', html }]);
    expect(result.cssFiles).toEqual([]);
    expect(result.jsFiles).toEqual([]);
    expect(result.imgAssets).toEqual([]);
    expect(localizeCssImages([{ css: `a{background:url('${path}.png')}`, baseDir: '.' }], root).mediaAssets).toEqual([]);
  }));

  it('does not read linked or fallback files through a symlink or as a directory', () => withSite(async (root, parent) => {
    writeFileSync(join(parent, 'outside.css'), '@font-face{font-family:Outside;src:url(https://example.test/font.woff2)}');
    writeFileSync(join(parent, 'outside.js'), 'outsideMarker();');
    writeFileSync(join(parent, 'outside.png'), png);
    symlinkSync(parent, join(root, 'linked'), 'junction');
    symlinkSync(join(parent, 'outside.css'), join(root, 'fallback.css'));
    symlinkSync(join(parent, 'outside.js'), join(root, 'fallback.js'));
    mkdirSync(join(root, 'directory.css'));
    const html = '<link rel="stylesheet" href="linked/outside.css"><link rel="stylesheet" href="directory.css"><style>a{background:url(linked/outside.png)}</style><img src="linked/outside.png">';
    writeFileSync(join(root, 'index.html'), html);
    const result = collectSourceAssets(root, [{ relPath: 'index.html', html }]);
    expect([result.cssFiles, result.jsFiles, result.imgAssets, result.mediaAssets]).toEqual([[], [], [], []]);
    vi.mocked(requestPinned).mockReset();
    const stage = await assets({ srcDir: root, site: ingest(root), themeMeta: { slug: 'test', name: 'Test' }, warn() {} }, { selfHostRemoteFonts: true, remoteAssetLookup: publicLookup });
    expect(requestPinned).not.toHaveBeenCalled();
    expect(stage.inventory.assets).toEqual([]);
    expect(foundation(ingest(root)).typography.body).not.toBe('Outside');
  }));

  it.each([foreign, 'D:\\outside.css', 'D:outside.css', '//example.test/share/outside.css'])('does not probe foreign-volume stylesheet paths: %s', (href) => withSite(async (root) => {
    writeFileSync(join(root, 'index.html'), `<link rel="stylesheet" href="${href}"><p>Home</p>`);
    const site = ingest(root);
    vi.mocked(fs.lstatSync).mockClear();
    vi.mocked(fs.realpathSync).mockClear();
    vi.mocked(fs.readFileSync).mockClear();
    await assets({ srcDir: root, site, themeMeta: { slug: 'test', name: 'Test' }, warn() {} }, {});
    // The static image collector may resolve the trusted root, but the
    // foreign stylesheet path must not reach any filesystem operation.
    expect(fs.lstatSync).not.toHaveBeenCalled();
    expect(fs.readFileSync).not.toHaveBeenCalled();
    expect(vi.mocked(fs.realpathSync).mock.calls.every(([path]) => path === root)).toBe(true);
  }));

  it.each(['image.php', 'image.phtml', '.htaccess', 'image.html', 'image.php.png', 'image.png', 'image.svg'])('rejects unsafe or mismatched local image %s', (name) => withSite((root) => {
    writeFileSync(join(root, name), name === 'image.php.png' ? png : '<svg xmlns="http://www.w3.org/2000/svg"><script/></svg>');
    expect(collectHtmlImages([{ relPath: 'index.html', html: `<img src="${name}">` }], root).imgAssets).toEqual([]);
  }));

  it.each(['photo.php', 'photo.svg', 'photo.html', 'photo.php.png'])('uses the validated raster suffix for %s', async (name) => {
    vi.mocked(requestPinned).mockReset().mockImplementation(async () => remoteResponse(png, 'image/png'));
    const result = await collectRemoteImageAssets([{ slug: 'home', html: `<img src="https://example.test/${name}">` }], {
      remoteAssetLookup: publicLookup,
    });
    expect(result.assets).toHaveLength(1);
    expect(result.assets[0].relPath).toMatch(/^assets\/img\/[\w-]+\.png$/);
  });

  it('rejects non-raster bytes even when labelled as an image', async () => {
    vi.mocked(requestPinned).mockReset().mockImplementation(async () => remoteResponse('<svg/>', 'image/png'));
    const result = await collectRemoteImageAssets([{ slug: 'home', html: '<img src="https://example.test/photo.png">' }], {
      remoteAssetLookup: publicLookup,
    });
    expect(result.assets).toEqual([]);
  });

  it.each([['wOF2', 'face.woff2'], ['<html>not a font</html>', undefined]])('validates remote font bytes before naming them', async (body, expected) => {
    vi.mocked(requestPinned).mockReset().mockImplementation(async () => remoteResponse(body, 'font/woff2'));
    const result = await selfHostFonts(
      [],
      [{ family: 'Example', src: 'https://example.test/face.php', format: 'woff2', style: 'normal', weight: '400' }],
      new RemoteAssetFetcher(undefined, publicLookup),
    );
    expect(result.assets.map((asset) => asset.relPath)).toEqual(expected ? [`assets/fonts/${expected}`] : []);
  });

  it('does not reuse an existing default theme directory', () => withSite(async (root) => {
    mkdirSync(join(root, 'theme'));
    await expect(siteToTheme(root)).rejects.toMatchObject({ code: 'EEXIST' });
    expect(existsSync(join(root, 'theme', 'style.css'))).toBe(false);
  }));

  it('checks source-backed assets again before writing them', () => withSite(async (root, parent) => {
    const sourcePath = join(root, 'image.png');
    const out = join(parent, 'output');
    writeFileSync(join(parent, 'outside.png'), png);
    symlinkSync(join(parent, 'outside.png'), sourcePath);
    const withImage = { ...model, assets: [{ relPath: 'assets/image.png', sourcePath }] };
    await expect(writeTheme(withImage, out, root)).rejects.toThrow(/inside the source root/);
    expect(existsSync(join(out, 'assets/image.png'))).toBe(false);
  }));

  it.each([['wOF2', true], ['<?php marker();', false]])('checks staged font bytes from any declared source root', (body, accepted) => withSite(async (root, parent) => {
    const staging = join(parent, 'staging');
    mkdirSync(staging);
    writeFileSync(join(staging, '0'), body);
    const out = join(parent, 'output');
    const withFont = { ...model, assets: [{ relPath: 'assets/fonts/face.woff2', sourcePath: join(staging, '0') }] };
    const write = writeTheme(withFont, out, [root, staging]);
    if (accepted) await expect(write).resolves.toContain('assets/fonts/face.woff2');
    else await expect(write).rejects.toThrow(/does not match its file type/);
    expect(existsSync(join(out, 'assets/fonts/face.woff2'))).toBe(accepted);
    await expect(writeTheme(withFont, join(parent, 'other'), root)).rejects.toThrow(/inside the source root/);
  }));

  it.each(['root', 'subdir', 'file'])('rejects symlinks at the output %s', (where) => withSite(async (root, parent) => {
    const out = join(root, 'output');
    if (where === 'root') symlinkSync(parent, out, 'junction');
    else {
      mkdirSync(out);
      if (where === 'subdir') symlinkSync(parent, join(out, 'templates'), 'junction');
      else symlinkSync(join(parent, 'outside.css'), join(out, 'style.css'));
    }
    await expect(writeTheme(model, out)).rejects.toThrow(/symlink/);
    expect(existsSync(join(parent, 'style.css'))).toBe(false);
    expect(existsSync(join(parent, 'outside.css'))).toBe(false);
  }));
});
