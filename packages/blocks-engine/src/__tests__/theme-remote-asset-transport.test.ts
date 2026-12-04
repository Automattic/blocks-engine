import { EventEmitter } from 'node:events';
import http, { type IncomingMessage, type RequestOptions } from 'node:http';
import https from 'node:https';
import { afterEach, expect, it, vi } from 'vitest';
import { fetchRemoteImage } from '../theme/index.js';
import { publicLookup, remoteResponse } from './helpers/remote-asset-response.js';

afterEach(() => { vi.restoreAllMocks(); });

it.each(['http', 'https'])('pins each %s hop without a second lookup and preserves origin identity', async (scheme) => {
  const client = scheme === 'https' ? https : http;
  const origin = `${scheme}://images.example.test.:8080`;
  const redirect = `${scheme}://other.example.test:8080/final.png`;
  const seen = new Set<string>();
  const remoteAssetLookup = vi.fn(async (host: string) => {
    if (seen.has(host)) return [{ address: '127.0.0.1', family: 4 }];
    seen.add(host);
    return host.startsWith('images.') ? publicLookup() : [{ address: '8.8.8.8', family: 4 }];
  });
  const request = vi.spyOn(client, 'request').mockImplementation(((_options: RequestOptions, callback: (res: IncomingMessage) => void) => {
    const req = new EventEmitter();
    return Object.assign(req, { end() {
      callback(request.mock.calls.length === 1
        ? remoteResponse('', 'text/plain', 302, redirect)
        : remoteResponse(Buffer.from('\x89PNG\r\n\x1a\n', 'latin1'), 'image/png'));
    } });
  }) as typeof client.request);

  expect(await fetchRemoteImage(`${origin}/start.png?q=1`, { remoteAssetLookup })).toMatchObject({ ok: true });
  expect(remoteAssetLookup.mock.calls).toEqual([['images.example.test'], ['other.example.test']]);
  expect(request).toHaveBeenCalledTimes(2);
  expect(request).toHaveBeenNthCalledWith(1, expect.objectContaining({
    hostname: '93.184.216.34', port: '8080', path: '/start.png?q=1', agent: false,
    headers: expect.objectContaining({ Host: 'images.example.test.:8080' }),
    ...(scheme === 'https' ? { servername: 'images.example.test', rejectUnauthorized: true } : {}),
  }), expect.any(Function));
  expect(request).toHaveBeenNthCalledWith(2, expect.objectContaining({
    hostname: '8.8.8.8', path: '/final.png',
    headers: expect.objectContaining({ Host: 'other.example.test:8080' }),
    ...(scheme === 'https' ? { servername: 'other.example.test', rejectUnauthorized: true } : {}),
  }), expect.any(Function));
});
