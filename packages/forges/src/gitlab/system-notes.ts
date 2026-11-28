/*
 * GitLab records title and description edits as system notes on the issue. The wording, checked
 * against the GitLab sources (`app/services/system_notes/issuables_service.rb`):
 *
 * - title edit: `changed title from **{old}** to **{new}**` (`change_title`);
 * - description edit: `changed the description` (`change_description`).
 *
 * Every match on those notes lives here, so a wording change in GitLab is fixed in one place.
 */

const CONTENT_CHANGE_PREFIXES = ['changed title', 'changed the description'] as const;

/** Whether a system note body records a title or description edit. */
export function isContentChangeNote(body: string): boolean {
  const text = body.trimStart();
  return CONTENT_CHANGE_PREFIXES.some((prefix) => text.startsWith(prefix));
}
