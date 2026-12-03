import { lookup } from 'node:dns/promises';
import { isIP } from 'node:net';
import { performance } from 'node:perf_hooks';
import { pipeline } from 'node:stream/promises';
import { createBrotliDecompress, createGunzip, createInflate } from 'node:zlib';
import { requestPinned } from './remote-asset-transport.js';

export type RemoteAssetLookup = (host: string) => Promise<Array<{ address: string; family: number }>>;

export interface RemoteAssetLimits {
  /** Total request attempts, including DNS failures and redirect hops. */
  maxRequests: number;
  /** Cumulative body bytes, including CSS and partial reads that fail. */
  maxTotalBytes: number;
  /** Wall-clock deadline from the start of remote collection, including DNS and reads. */
  deadlineMs: number;
  /** Stop requesting a host after this many failures in the run (minimum 1). */
  maxFailuresPerHost: number;
}

const DEFAULT_LIMITS: RemoteAssetLimits = {
  maxRequests: 128,
  maxTotalBytes: 32 * 1024 * 1024,
  deadlineMs: 30_000,
  maxFailuresPerHost: 3,
};

const REDIRECTS = new Set([301, 302, 303, 307, 308]);
const MAX_REDIRECTS = 5;
export const DEFAULT_REMOTE_REQUEST = { timeoutMs: 10_000, maxBytes: 10 * 1024 * 1024 };

interface RequestPolicy {
  timeoutMs: number;
  maxBytes: number;
  allowedSchemes?: readonly string[];
  headers?: Record<string, string>;
  accept?: (contentType: string) => void;
}

/** One instance per collection/build. Callers download serially. */
export class RemoteAssetFetcher {
  private readonly limits: RemoteAssetLimits;
  private readonly failures = new Map<string, number>();
  private readonly deadline: number;
  private deadlineReached = false;
  private requests = 0;
  private bytes = 0;

  constructor(
    limits: Partial<RemoteAssetLimits> = {},
    private readonly resolveHost: RemoteAssetLookup = (host) => lookup(host, { all: true })
  ) {
    this.limits = {
      maxRequests: nonNegativeInteger(limits.maxRequests, DEFAULT_LIMITS.maxRequests),
      maxTotalBytes: nonNegativeInteger(limits.maxTotalBytes, DEFAULT_LIMITS.maxTotalBytes),
      deadlineMs: nonNegativeInteger(limits.deadlineMs, DEFAULT_LIMITS.deadlineMs),
      maxFailuresPerHost: Math.max(1, nonNegativeInteger(limits.maxFailuresPerHost, DEFAULT_LIMITS.maxFailuresPerHost)),
    };
    this.deadline = performance.now() + this.limits.deadlineMs;
  }

  get exhausted(): string | undefined {
    if (this.deadlineReached || performance.now() >= this.deadline) return 'remote asset deadline reached';
    if (this.requests >= this.limits.maxRequests) return 'remote asset request budget reached';
    if (this.bytes >= this.limits.maxTotalBytes) return 'remote asset byte budget reached';
  }

  async get(start: URL, policy: RequestPolicy): Promise<{ url: URL; bytes: Uint8Array; contentType: string }> {
    const controller = new AbortController();
    const started = performance.now();
    const end = Math.min(this.deadline, started + policy.timeoutMs);
    const timeError = () => new Error(end === this.deadline ? 'remote asset deadline reached' : 'remote asset request timeout');
    const timer = setTimeout(() => {
      if (end === this.deadline) this.deadlineReached = true;
      controller.abort(timeError());
    }, Math.min(2 ** 31 - 1, Math.max(0, Math.ceil(end - started))));
    const { signal } = controller;
    let url = start;
    try {
      for (let hop = 0; ; hop++) {
        const exhausted = this.exhausted;
        if (exhausted) throw new Error(exhausted);
        if (performance.now() >= end) throw timeError();
        const host = url.hostname.replace(/^\[|\]$/g, '').replace(/\.+$/, '');
        if ((this.failures.get(host) ?? 0) >= this.limits.maxFailuresPerHost) {
          throw new HostLimitError(`remote asset host failure limit reached: ${host}`);
        }
        this.requests++;
        try {
          validateUrl(url, host, policy.allowedSchemes);
          const family = isIP(host);
          const results = family ? [{ address: host, family }] : await abortable(this.resolveHost(host), signal);
          if (results.length === 0) throw new Error('host has no addresses');
          for (const { address, family } of results) {
            if (!isPublicIp(address, family)) throw new Error('host has a non-public IP address');
          }
          if (performance.now() >= end) throw timeError();
          signal.throwIfAborted();
          // Prefer IPv4 on dual-stack hosts so an unavailable IPv6 route doesn't drop the asset.
          const pinned = results.find(({ family }) => family === 4) ?? results[0];
          const res = await requestPinned(url, pinned.address, signal, policy.headers);
          try {
            const status = res.statusCode ?? 0;
            if (REDIRECTS.has(status) && res.headers.location) {
              if (hop >= MAX_REDIRECTS) throw new Error(`too many redirects (> ${MAX_REDIRECTS})`);
              url = new URL(res.headers.location, url);
              continue;
            }
            if (status < 200 || status >= 300) throw new Error(`HTTP ${status}`);
            const contentType = res.headers['content-type']?.split(';', 1)[0]?.trim().toLowerCase() ?? '';
            policy.accept?.(contentType);
            const chunks: Buffer[] = [];
            let total = 0;
            const consume = async (body: AsyncIterable<Buffer>) => {
              for await (const chunk of body) {
                total += chunk.byteLength;
                this.bytes += chunk.byteLength;
                if (this.bytes > this.limits.maxTotalBytes) throw new Error('remote asset byte budget exceeded');
                if (total > policy.maxBytes) throw new Error(`remote asset response exceeds max bytes (${policy.maxBytes})`);
                if (performance.now() >= end) throw timeError();
                chunks.push(chunk);
              }
            };
            // Some servers send compressed responses even when asked for identity.
            const encoding = res.headers['content-encoding']?.toLowerCase().trim();
            switch (encoding) {
              case undefined: case '': case 'identity': await consume(res); break;
              case 'gzip': case 'x-gzip': await pipeline(res, createGunzip(), consume, { signal }); break;
              case 'deflate': await pipeline(res, createInflate(), consume, { signal }); break;
              case 'br': await pipeline(res, createBrotliDecompress(), consume, { signal }); break;
              default: throw new Error('unsupported content encoding');
            }
            if (performance.now() >= end) throw timeError();
            const body = chunks.length === 1 ? chunks[0] : Buffer.concat(chunks, total);
            return { url, bytes: new Uint8Array(body.buffer, body.byteOffset, body.byteLength), contentType };
          } finally {
            res.destroy();
          }
        } catch (err) {
          this.failures.set(host, (this.failures.get(host) ?? 0) + 1);
          throw err;
        }
      }
    } catch (err) {
      throw signal.aborted ? signal.reason : err;
    } finally {
      clearTimeout(timer);
    }
  }
}

export class HostLimitError extends Error {}

export function nonNegativeInteger(value: number | undefined, fallback: number): number {
  return value === undefined || !Number.isFinite(value) ? fallback : Math.max(0, Math.floor(value));
}

function validateUrl(url: URL, host: string, allowedSchemes?: readonly string[]): void {
  if ((url.protocol !== 'http:' && url.protocol !== 'https:') ||
    (allowedSchemes && !allowedSchemes.includes(url.protocol))) {
    throw new Error(`disallowed URL scheme "${url.protocol}"`);
  }
  if (url.username || url.password) throw new Error('URL credentials not allowed');
  if (!isIP(host) && (!host.includes('.') || host.endsWith('.localhost') || host.endsWith('.local'))) {
    throw new Error('local or single-label hostname not allowed');
  }
}

function isPublicIp(address: string, family: number): boolean {
  if (address.includes('%') || isIP(address) !== family) return false;
  if (family === 4) {
    const [a, b, c] = address.split('.').map(Number);
    return !(a === 0 || a === 10 || a === 127 || a >= 224 ||
      (a === 100 && b >= 64 && b <= 127) || (a === 169 && b === 254) ||
      (a === 172 && b >= 16 && b <= 31) || (a === 192 && b === 168) ||
      (a === 192 && b === 0 && (c === 0 || c === 2)) || (a === 192 && b === 88 && c === 99) ||
      (a === 198 && (b === 18 || b === 19 || (b === 51 && c === 100))) ||
      (a === 203 && b === 0 && c === 113));
  }
  if (family !== 6) return false;
  // WHATWG serializes alternate spellings (including dotted tails) before classification.
  const [first, second = '0'] = new URL(`http://[${address}]/`).hostname.slice(1, -1).split(':');
  const a = parseInt(first, 16);
  const b = parseInt(second || '0', 16);
  // Require global unicast space, excluding special-purpose assignments within it.
  // This rejects IPv4-mapped/translated/compatible, NAT64, local and multicast space.
  return a >= 0x2000 && a <= 0x3fff &&
    !(a === 0x2001 && (b <= 0x1ff || b === 0xdb8)) && // IETF assignments (including Teredo), documentation
    a !== 0x2002 && // 6to4
    a !== 0x3ffe && // former 6bone
    !(a === 0x3fff && b <= 0xfff); // documentation
}

/** OS DNS lookup may continue in the background, but cannot start a request after abort. */
async function abortable<T>(operation: Promise<T>, signal: AbortSignal): Promise<T> {
  let abort: () => void = () => {};
  try {
    return await Promise.race([operation, new Promise<never>((_, reject) => {
      abort = () => reject(signal.reason);
      if (signal.aborted) abort();
      else signal.addEventListener('abort', abort, { once: true });
    })]);
  } finally {
    signal.removeEventListener('abort', abort);
  }
}
