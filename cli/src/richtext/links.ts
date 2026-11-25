/** Link rules shared by the two conversions. */

/** Same rule as the server (RichTextValidator::LINK_PATTERN, on the trimmed URL): http(s) with a host, or mailto. */
export const SAFE_LINK = /^(?:https?:\/\/[^\s/?#]+|mailto:\S)/i;

/** Prefix of a local file (Markdown -> TipTap) or of an attachment ID (TipTap -> Markdown). */
export const ATTACHMENT_PREFIX = 'attachment:';

/** Default name of an attachment node without name, as in the web editor. */
export const DEFAULT_ATTACHMENT_NAME = 'Attachment';
