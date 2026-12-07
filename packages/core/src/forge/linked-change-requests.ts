import type { ForgeChangeRequest } from './forge-client.js';

/** A pull/merge request as an adapter reads it, from the forge's closing or mentioning list. */
export interface LinkedChangeRequestRead extends Omit<ForgeChangeRequest, 'closes'> {
  /** Closed without being merged: it will never close the issue. */
  readonly abandoned: boolean;
}

/**
 * The requests linked to an issue, from the forge's two lists: those that close it, then those
 * that only mention it. Each request comes once (a closing request is often in both lists, and
 * keeps `closes`), in the order the forge gave it, and an abandoned one not at all.
 */
export function mergeLinkedChangeRequests(
  closing: readonly LinkedChangeRequestRead[],
  mentioning: readonly LinkedChangeRequestRead[],
): ForgeChangeRequest[] {
  const result = new Map<string, ForgeChangeRequest>();
  for (const [requests, closes] of [
    [closing, true],
    [mentioning, false],
  ] as const) {
    for (const { abandoned, ...request } of requests) {
      if (abandoned || result.has(request.url)) continue;
      result.set(request.url, { ...request, closes });
    }
  }
  return [...result.values()];
}
