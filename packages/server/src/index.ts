import { PRODUCT_NAME } from '@kanbai/core';
import { FORGE_KINDS } from '@kanbai/forges';
import { DEFAULT_PORT } from './app.js';

export {
  DEFAULT_PORT,
  createApp,
  type AppType,
  type CreateAppOptions,
  type HostUser,
} from './app.js';
export {
  INTERNAL_ERROR_MESSAGE,
  RefusalError,
  errorBody,
  errorResponse,
  loginCommand,
  redactSecrets,
  refusalStatus,
  refuse,
  type ErrorBody,
  type ErrorResponse,
} from './errors.js';
export { allowedOrigins } from './security.js';
export {
  createServices,
  type CreateServicesOptions,
  type ForgeMode,
  type Services,
} from './services.js';
export { startServer, type RunningServer, type StartServerOptions } from './start.js';

/** Short description of the server, used in logs. */
export function describeServer(port: number = DEFAULT_PORT): string {
  return `${PRODUCT_NAME} server on http://127.0.0.1:${port} (forges: ${FORGE_KINDS.join(', ')})`;
}
