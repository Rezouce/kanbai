import { PRODUCT_NAME } from '@kanbai/core';

/** Forge kinds KanbAI can talk to. */
export const FORGE_KINDS = ['github', 'gitlab'] as const;

export type ForgeKind = (typeof FORGE_KINDS)[number];

/** User agent sent to the forge APIs. */
export const USER_AGENT = PRODUCT_NAME;
