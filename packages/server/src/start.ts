import type { AddressInfo } from 'node:net';
import { createAdaptorServer } from '@hono/node-server';
import { createApp, DEFAULT_PORT, type CreateAppOptions } from './app.js';

export interface StartServerOptions extends Omit<CreateAppOptions, 'port'> {
  /** Default `DEFAULT_PORT`. 0 picks a free port. */
  readonly port?: number;
}

/** The server acts with the user's forge tokens: it never listens elsewhere. */
const HOST = '127.0.0.1';

export interface RunningServer {
  /** The port the server listens on. */
  readonly port: number;
  /** `http://127.0.0.1:<port>`. */
  readonly url: string;
  /** Stops accepting connections and resolves once open ones are closed. */
  close(): Promise<void>;
  /** Aborted once the server is closed: work started for it (a request to GitHub) stops. */
  readonly closed: AbortSignal;
}

/** Starts the HTTP server on `127.0.0.1`. Rejects when the port cannot be bound (in use). */
export function startServer(options: StartServerOptions): Promise<RunningServer> {
  let port = options.port ?? DEFAULT_PORT;
  const app = createApp({ ...options, port: () => port });
  const server = createAdaptorServer({ fetch: app.fetch, hostname: HOST });

  return new Promise((resolve, reject) => {
    server.once('error', reject);
    server.listen(port, HOST, () => {
      server.off('error', reject);
      port = (server.address() as AddressInfo).port;
      const closed = new AbortController();
      server.once('close', () => closed.abort());
      resolve({
        closed: closed.signal,
        port,
        url: `http://${HOST}:${String(port)}`,
        close: () =>
          new Promise<void>((done, fail) => {
            server.close((error) => (error ? fail(error) : done()));
            if ('closeAllConnections' in server) server.closeAllConnections();
          }),
      });
    });
  });
}
