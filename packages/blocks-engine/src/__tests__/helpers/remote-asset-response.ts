import type { IncomingMessage } from 'node:http';
import { Readable } from 'node:stream';

export const publicLookup = async () => [{ address: '93.184.216.34', family: 4 }];

export function remoteResponse(
  body: string | Uint8Array,
  contentType: string,
  statusCode = 200,
  location?: string
): IncomingMessage {
  return Object.assign(Readable.from([Buffer.from(body)]), {
    statusCode,
    headers: { 'content-type': contentType, location },
  }) as IncomingMessage;
}
