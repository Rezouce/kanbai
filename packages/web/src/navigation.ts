import type { RouteLocationNormalizedLoaded } from 'vue-router';

/*
 * Sections of the side navigation and the route meta that picks the highlighted one. Apart from
 * the router, so that a screen reads them without importing the router, which imports every
 * screen.
 */

/** A section of the side navigation. */
export type SectionKey = 'backlog' | 'kanban' | 'reports' | 'reviews' | 'repositories';

declare module 'vue-router' {
  interface RouteMeta {
    /** Title of the screen, shown in the header and the browser tab. */
    title: string;
    /** Navigation section the screen belongs to, highlighted in the side navigation. */
    section?: SectionKey;
    /**
     * Sections the screen is opened from, named by `?from=` in its address: the navigation then
     * highlights that one instead of `section`, and the screen leads back to it.
     */
    openedFrom?: readonly SectionKey[];
  }
}

/**
 * The section a screen was opened from, by the `?from=` of its address when the screen accepts
 * it (`meta.openedFrom`); undefined otherwise. It survives a reload, unlike the history.
 */
export function sectionFrom(
  route: Pick<RouteLocationNormalizedLoaded, 'meta' | 'query'>,
): SectionKey | undefined {
  const from = route.query['from'];
  return route.meta.openedFrom?.find((section) => section === from);
}
