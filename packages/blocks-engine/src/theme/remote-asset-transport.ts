import http, { type IncomingMessage } from 'node:http';
import https from 'node:https';
import { isIP } from 'node:net';

/** Direct GET; no proxy, pooled socket, resolver, or automatic redirect. */
export function requestPinned(
  url: URL,
  address: string,
  signal: AbortSignal,
  headers?: Record<string, string>
): Promise<IncomingMessage> {
  const hostname = url.hostname.replace(/^\[|\]$/g, '').replace(/\.+$/, '');
  const secure = url.protocol === 'https:';
  return new Promise((resolve, reject) => {
    const req = (secure ? https : http).request({
      hostname: address,
      port: url.port || (secure ? 443 : 80),
      path: url.pathname + url.search,
      headers: { Accept: '*/*', 'Accept-Encoding': 'identity', 'User-Agent': 'node', ...headers, Host: url.host },
      agent: false,
      signal,
      ...(secure ? { servername: isIP(hostname) ? '' : hostname, rejectUnauthorized: true } : {}),
    }, resolve);
    req.once('error', reject);
    req.end();
  });
}
