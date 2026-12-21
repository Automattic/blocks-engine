import { randomUUID } from 'node:crypto';
import { lstat, mkdir, readFile, realpath, rename, rm, writeFile } from 'node:fs/promises';
import { dirname, relative, resolve, sep } from 'node:path';
import { isInside, sourceFile, unsafeSegment } from './asset-paths.js';
import { matchesCarriedAsset } from './asset-types.js';
import type { AssetFile, ThemeModel } from './types.js';

type FileContent = string | Uint8Array;

/**
 * Write a theme model. Files carried by path must be regular files inside one
 * of the given source roots, and their bytes must match their image or font name.
 */
export async function writeTheme(
  model: ThemeModel,
  outDir: string,
  sourceRoot: string | readonly string[] | undefined = undefined
): Promise<string[]> {
  const output = resolve(outDir);
  await mkdir(dirname(output), { recursive: true });
  await ensureDirectory(output);
  const root = await realpath(output);
  for (const subdir of ['templates', 'parts', 'patterns']) {
    await ensureDirectory(resolve(root, subdir), root);
  }
  const sourceRoots = sourceRoot === undefined ? [] : typeof sourceRoot === 'string' ? [sourceRoot] : [...sourceRoot];

  const files: Array<[string, FileContent]> = [
    ['style.css', model.styleCss],
    ...(model.functionsPhp ? [['functions.php', model.functionsPhp] as [string, FileContent]] : []),
    ['theme.json', JSON.stringify(model.themeJson, null, 2) + '\n'],
    ...recordFiles('templates', model.templates),
    ...recordFiles('parts', model.parts),
    ...recordFiles('patterns', model.patterns),
    ...jsonRecordFiles('styles/blocks', model.styleBlocks ?? {}),
  ];

  const assetPaths = model.assets.map((asset) => safeRelativePath(asset.relPath));
  const written: string[] = [];
  const writeFileInTheme = async (relativePath: string, content: () => Promise<FileContent>) => {
    const safePath = safeRelativePath(relativePath);
    const target = resolve(root, safePath);
    if (!isInside(root, target)) throw new Error('theme path must stay inside outDir');
    await ensureDirectory(dirname(target), root);
    if (!isInside(root, await realpath(dirname(target)))) throw new Error('theme directory escapes outDir');
    if ((await pathStat(target))?.isSymbolicLink()) throw new Error(`refusing symlink at theme target: ${target}`);
    await atomicWrite(target, await content());
    written.push(safePath);
  };

  for (const [relativePath, content] of files) {
    await writeFileInTheme(relativePath, async () => content);
  }
  // Load carried assets one at a time so staged remote bodies are never all in memory.
  for (const [index, asset] of model.assets.entries()) {
    await writeFileInTheme(assetPaths[index], () => assetContent(asset, sourceRoots));
  }
  return written;
}

function recordFiles(baseDir: string, files: Record<string, string>): Array<[string, string]> {
  return Object.entries(files)
    .sort(([a], [b]) => a.localeCompare(b))
    .map(([key, content]) => [recordRelativePath(baseDir, key), content]);
}

function jsonRecordFiles(
  baseDir: string,
  files: Record<string, Record<string, unknown>>
): Array<[string, string]> {
  return Object.entries(files)
    .sort(([a], [b]) => a.localeCompare(b))
    .map(([key, content]) => [
      recordRelativePath(baseDir, key),
      JSON.stringify(content, null, 2) + '\n',
    ]);
}

function recordRelativePath(baseDir: string, key: string): string {
  const trimmed = key.trim();
  if (trimmed.startsWith(`${baseDir}/`) || trimmed.includes('/')) {
    return safeRelativePath(trimmed);
  }

  const filename = /\.[a-z0-9]+$/i.test(trimmed) ? trimmed : `${trimmed}.html`;
  return safeRelativePath(`${baseDir}/${filename}`);
}

async function assetContent(asset: AssetFile, sourceRoots: readonly string[]): Promise<FileContent> {
  if (asset.bytes) return asset.bytes;
  if (asset.sourcePath) {
    if (sourceRoots.length === 0) throw new Error('sourceRoot is required for source-backed theme assets');
    const path = await carriedSourceFile(asset.sourcePath, sourceRoots);
    if (!path) throw new Error('theme asset must be a regular file inside the source root');
    const bytes = await readFile(path);
    if (!matchesCarriedAsset(bytes, asset.relPath)) throw new Error('theme asset does not match its file type');
    return bytes;
  }
  return new Uint8Array();
}

async function carriedSourceFile(sourcePath: string, sourceRoots: readonly string[]): Promise<string | undefined> {
  const abs = resolve(sourcePath);
  for (const sourceRoot of sourceRoots) {
    const root = await realpath(sourceRoot);
    const lexicalRoot = resolve(sourceRoot);
    const base = isInside(lexicalRoot, abs) ? lexicalRoot : root;
    if (!isInside(base, abs)) continue;
    return sourceFile(root, relative(base, abs).split(sep).join('/'));
  }
  return undefined;
}

async function pathStat(path: string) {
  try {
    return await lstat(path);
  } catch (error) {
    if ((error as NodeJS.ErrnoException).code !== 'ENOENT') throw error;
    return undefined;
  }
}

/** Create a directory without following links at it or below `within`. */
async function ensureDirectory(path: string, within?: string): Promise<void> {
  const parent = dirname(path);
  if (within !== undefined && parent !== within && isInside(within, parent)) await ensureDirectory(parent, within);
  if (!(await pathStat(path))) {
    await mkdir(path).catch((error: NodeJS.ErrnoException) => {
      if (error.code !== 'EEXIST') throw error;
    });
  }
  if (!(await lstat(path)).isDirectory()) throw new Error(`theme directory must not be a symlink: ${path}`);
}

async function atomicWrite(path: string, content: FileContent): Promise<void> {
  const tmpPath = resolve(dirname(path), `.blocks-engine-${randomUUID()}.tmp`);
  try {
    await writeFile(tmpPath, content, { flag: 'wx' });
    await rename(tmpPath, path);
  } catch (error) {
    await rm(tmpPath, { force: true }).catch(() => {});
    throw error;
  }
}

function safeRelativePath(path: string): string {
  if (path.split('/').some((segment) => !segment || unsafeSegment(segment))) {
    throw new Error(`theme path must stay relative to outDir: ${path}`);
  }
  return path;
}
