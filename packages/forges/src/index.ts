import { PRODUCT_NAME } from '@kanbai/core';

export { FORGE_KINDS, type ForgeKind } from './forge-kind.js';
export * from './auth/index.js';

/** User agent sent to the forge APIs. */
export const USER_AGENT = PRODUCT_NAME;
