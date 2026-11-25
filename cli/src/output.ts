/** Minimal writable stream: process.stdout / process.stderr, or a collector in tests. */
export interface Writer {
  write(chunk: string | Uint8Array): unknown;
}

/**
 * Printing helpers shared by the commands. stdout carries the result (text, `--json` document or
 * binary content), stderr carries errors and refusals. Never print the token.
 */
export class Output {
  constructor(
    readonly stdout: Writer,
    readonly stderr: Writer,
    private readonly jsonMode: () => boolean = () => false,
  ) {}

  /** True when the global `--json` option is set. */
  get json(): boolean {
    return this.jsonMode();
  }

  /** Prints a line of text on stdout. */
  line(text = ''): void {
    this.stdout.write(`${text}\n`);
  }

  /** Prints several lines of text on stdout. */
  lines(lines: readonly string[]): void {
    for (const line of lines) {
      this.line(line);
    }
  }

  /** Prints a line on stderr. */
  error(text: string): void {
    this.stderr.write(text.endsWith('\n') ? text : `${text}\n`);
  }

  /** Prints a value as indented JSON on stdout. */
  printJson(value: unknown): void {
    this.stdout.write(`${JSON.stringify(value, null, 2)}\n`);
  }

  /** Writes raw bytes on stdout (binary content, e.g. `attachment get -o -`). */
  raw(data: Uint8Array): void {
    this.stdout.write(data);
  }

  /**
   * Prints a command result: with `--json`, `json` (default: `value`) as indented JSON and nothing else;
   * otherwise calls `render`, which prints the human-readable form.
   */
  result(value: unknown, render: () => void, json: unknown = value): void {
    if (this.json) {
      this.printJson(json);

      return;
    }
    render();
  }

  /** Prints a compact table on stdout: columns padded to their widest cell, separated by two spaces. */
  table(headers: readonly string[], rows: readonly (readonly string[])[]): void {
    this.lines(formatTable(headers, rows));
  }
}

/** Formats a compact table (see `Output.table`); trailing spaces are trimmed. */
export function formatTable(headers: readonly string[], rows: readonly (readonly string[])[]): string[] {
  const all = [headers, ...rows];
  const widths = headers.map((_, column) => Math.max(...all.map((row) => (row[column] ?? '').length)));

  return all.map((row) =>
    widths
      .map((width, column) => (row[column] ?? '').padEnd(width))
      .join('  ')
      .trimEnd(),
  );
}
