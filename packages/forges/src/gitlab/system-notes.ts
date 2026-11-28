/*
 * GitLab records title and description edits as system notes on the issue. The wording, checked
 * against the GitLab sources (`app/services/system_notes/issuables_service.rb` and
 * `Issuable::CommonSystemNotesService#handle_description_change_note`):
 *
 * - title edit: `changed title from **{old}** to **{new}**` (`change_title`);
 * - description edit: `changed the description` (`change_description`);
 * - description edit that also ticks or unticks a checkbox: only one note per changed item,
 *   `marked the checklist item **{text}** as completed` / `as incomplete` (`change_task`; older
 *   versions write `marked the task ...`), and no `changed the description` note. Ticking a
 *   checkbox edits the body, as it does on GitHub, so it is a content change too.
 *
 * Every match on those notes lives here, so a wording change in GitLab is fixed in one place.
 */

const CONTENT_CHANGE_PREFIXES = [
  'changed title',
  'changed the description',
  'marked the checklist item',
  'marked the task',
] as const;

/** Whether a system note body records a title or description edit. */
export function isContentChangeNote(body: string): boolean {
  const text = body.trimStart();
  return CONTENT_CHANGE_PREFIXES.some((prefix) => text.startsWith(prefix));
}
