import { readFileSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { describe, expect, it } from 'vitest';
import { docToMarkdown, FileCollector, markdownToDoc, type TipTapDoc } from '../../src/richtext/index.js';
import { serverProblems, sharedIndexes } from './serverRules.js';

interface Fixture {
  name: string;
  source: string;
  documents: Array<{ markdown: string; document: TipTapDoc }>;
  files: string[];
}

const BASE = resolve('/work');
const fixtures = JSON.parse(readFileSync(new URL('./fixtures/server-documents.json', import.meta.url), 'utf8')) as Fixture[];

describe('compatibility with the documents accepted by the server', () => {
  it.each(fixtures.map((fixture) => [fixture.name, fixture] as const))('produces the fixture document: %s', (_, fixture) => {
    const files = new FileCollector(BASE);

    const produced = fixture.documents.map(({ markdown }) => markdownToDoc(markdown, files));

    expect(produced).toEqual(fixture.documents.map(({ document }) => document));
    expect(files.files).toEqual(fixture.files.map((file) => join(BASE, file)));
    for (const document of produced) {
      expect(serverProblems(document, files.size)).toEqual([]);
    }
    if (produced.length === 2) {
      expect(sharedIndexes(produced[0], produced[1])).toEqual([]);
    }
  });
});

const REALISTIC = `# Login fails behind the proxy

When the \`X-Forwarded-Proto\` header is missing, the login form posts to **http** and the session
cookie (flagged *Secure*) is ~~dropped~~ never sent back. See [the RFC](https://www.rfc-editor.org/rfc/rfc7239)
or ask ops@example.com.

![Login error](shots/login-error.png "After submit")

## Steps

1. Open the app through the proxy
2. Submit valid credentials:
   - user \`alice\`
   - any password
3. Observe the redirect loop

> Seen on staging only, see [proxy logs](attachment:logs/proxy.log).

\`\`\`nginx
proxy_set_header X-Forwarded-Proto $scheme;
\`\`\`

---

Contact: snake_case_name, 2 * 3 < 7, [brackets] and a #hash.`;

describe('round trip Markdown -> TipTap -> Markdown', () => {
  it('keeps a realistic description, rendering the files with their attachment IDs once stored', () => {
    const files = new FileCollector(BASE);
    const doc = markdownToDoc(REALISTIC, files);
    expect(serverProblems(doc, files.size)).toEqual([]);
    expect(files.files).toEqual([join(BASE, 'shots', 'login-error.png'), join(BASE, 'logs', 'proxy.log')]);

    // What the server stores: fileIndex rewritten as attachmentId (FileReferences::rewrite).
    const stored = JSON.parse(JSON.stringify(doc).replace(/"fileIndex":(\d+)/g, (_, index: string) => `"attachmentId":${100 + Number(index)}`)) as TipTapDoc;
    const markdown = docToMarkdown(stored);

    expect(markdown).toBe(`# Login fails behind the proxy

When the \`X-Forwarded-Proto\` header is missing, the login form posts to **http** and the session
cookie (flagged *Secure*) is ~~dropped~~ never sent back. See [the RFC](https://www.rfc-editor.org/rfc/rfc7239)
or ask [ops@example.com](mailto:ops@example.com).

![Login error](attachment:100 "After submit")

## Steps

1. Open the app through the proxy
2. Submit valid credentials:
   - user \`alice\`
   - any password
3. Observe the redirect loop

> Seen on staging only, see
>
> [proxy logs](attachment:101)
>
> .

\`\`\`nginx
proxy_set_header X-Forwarded-Proto $scheme;
\`\`\`

---

Contact: snake_case_name, 2 \\* 3 \\< 7, \\[brackets\\] and a #hash.`);

    // Read back (with the local paths instead of the IDs), the document is the same.
    const again = markdownToDoc(markdown.replace('attachment:100', 'shots/login-error.png').replace('attachment:101', 'attachment:logs/proxy.log'), new FileCollector(BASE));
    expect(again).toEqual(doc);
  });

  it('is stable on the text it renders', () => {
    const files = new FileCollector(BASE);
    const doc = markdownToDoc('Plain *text* with `code`, **bold _mix_** and a [link](https://example.com).\n\n- a\n- b', files);

    expect(markdownToDoc(docToMarkdown(doc), new FileCollector(BASE))).toEqual(doc);
  });
});
