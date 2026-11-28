/** Forge kinds KanbAI can talk to. */
export const FORGE_KINDS = ['github', 'gitlab'] as const;

export type ForgeKind = (typeof FORGE_KINDS)[number];
