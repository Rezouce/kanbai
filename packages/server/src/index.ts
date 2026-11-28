import { PRODUCT_NAME } from '@kanbai/core';
import { FORGE_KINDS } from '@kanbai/forges';

/** Default port of `kanbai serve`. */
export const DEFAULT_PORT = 4242;

/** Short description of the server, used in logs. */
export function describeServer(port: number = DEFAULT_PORT): string {
  return `${PRODUCT_NAME} server on http://127.0.0.1:${port} (forges: ${FORGE_KINDS.join(', ')})`;
}
