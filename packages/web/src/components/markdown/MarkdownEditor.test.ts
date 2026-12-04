import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { ref } from 'vue';
import { fakeApi, type FakeRoutes } from '../../testing/fake-api.js';
import MarkdownEditor from './MarkdownEditor.vue';

/** Mounts the editor bound to a ref, as a parent using `v-model` would. */
function mountEditor(initial: string) {
  const value = ref(initial);
  const wrapper = mount(MarkdownEditor, {
    props: {
      label: 'Description',
      placeholder: 'Describe the task',
      modelValue: value.value,
      'onUpdate:modelValue': (next: string) => {
        value.value = next;
        void wrapper.setProps({ modelValue: next });
      },
    },
    attachTo: document.body,
  });
  return { wrapper, value };
}

const textarea = (wrapper: ReturnType<typeof mountEditor>['wrapper']) =>
  wrapper.get<HTMLTextAreaElement>('[data-testid="markdown-input"]');

describe('MarkdownEditor', () => {
  it('shows the text and the placeholder in the Write tab', () => {
    const { wrapper } = mountEditor('Initial');

    expect(textarea(wrapper).element.value).toBe('Initial');
    expect(textarea(wrapper).attributes('placeholder')).toBe('Describe the task');
    expect(textarea(wrapper).attributes('aria-label')).toBe('Description');
    expect(wrapper.get('[data-testid="markdown-tab-write"]').attributes('aria-selected')).toBe(
      'true',
    );
    wrapper.unmount();
  });

  it('emits the text exactly as typed, without trimming or reformatting', async () => {
    const { wrapper, value } = mountEditor('');
    const typed = '  **Bold**  \n\n\t- [ ] item  \n\n';

    await textarea(wrapper).setValue(typed);

    expect(value.value).toBe(typed);
    wrapper.unmount();
  });

  it('keeps the text when switching to Preview and back', async () => {
    const { wrapper, value } = mountEditor('');
    await textarea(wrapper).setValue('# Title\n\n- [x] done');

    await wrapper.get('[data-testid="markdown-tab-preview"]').trigger('click');
    const preview = wrapper.get('[data-testid="markdown-preview"]');
    expect(preview.get('h1').text()).toBe('Title');
    expect(preview.get<HTMLInputElement>('input[type="checkbox"]').element.checked).toBe(true);
    expect(textarea(wrapper).isVisible()).toBe(false);

    await wrapper.get('[data-testid="markdown-tab-write"]').trigger('click');
    expect(wrapper.find('[data-testid="markdown-preview"]').exists()).toBe(false);
    expect(textarea(wrapper).isVisible()).toBe(true);
    expect(textarea(wrapper).element.value).toBe('# Title\n\n- [x] done');
    expect(value.value).toBe('# Title\n\n- [x] done');
    wrapper.unmount();
  });

  it('says when there is nothing to preview', async () => {
    const { wrapper } = mountEditor('   ');

    await wrapper.get('[data-testid="markdown-tab-preview"]').trigger('click');

    expect(wrapper.get('[data-testid="markdown-preview"]').text()).toBe('Nothing to preview.');
    wrapper.unmount();
  });

  it('moves between tabs with the arrow keys', async () => {
    const { wrapper } = mountEditor('text');
    const write = wrapper.get('[data-testid="markdown-tab-write"]');

    await write.trigger('keydown', { key: 'ArrowRight' });

    const preview = wrapper.get('[data-testid="markdown-tab-preview"]');
    expect(preview.attributes('aria-selected')).toBe('true');
    expect(document.activeElement).toBe(preview.element);
    await preview.trigger('keydown', { key: 'ArrowRight' });
    expect(write.attributes('aria-selected')).toBe('true');
    wrapper.unmount();
  });
});

describe('MarkdownEditor files', () => {
  const GITLAB = { forge: 'gitlab', host: 'gitlab.example.com', path: 'group/web' } as const;
  const GITHUB = { forge: 'github', host: 'github.com', path: 'acme/api' } as const;
  const UPLOADS = 'POST /api/repos/gitlab.example.com/group/web/uploads';

  function mountWithFiles(
    initial: string,
    repo: typeof GITLAB | typeof GITHUB,
    routes: FakeRoutes = {},
    baseUrl?: string,
  ) {
    const api = fakeApi(routes);
    const value = ref(initial);
    const uploading = ref(false);
    const wrapper = mount(MarkdownEditor, {
      props: {
        label: 'Description',
        repo,
        baseUrl,
        modelValue: value.value,
        'onUpdate:modelValue': (next: string) => {
          value.value = next;
          void wrapper.setProps({ modelValue: next });
        },
        'onUpdate:uploading': (next: boolean) => {
          uploading.value = next;
        },
      },
      global: { provide: api.provide },
      attachTo: document.body,
    });
    return { wrapper, value, uploading, api };
  }

  /** Chooses `files` in the hidden file input, as the Attach button's dialog does. */
  async function choose(wrapper: VueWrapper, files: File[]): Promise<void> {
    const input = wrapper.get<HTMLInputElement>('[data-testid="markdown-file-input"]');
    Object.defineProperty(input.element, 'files', { value: files, configurable: true });
    await input.trigger('change');
  }

  it('uploads a chosen file on GitLab and puts its Markdown at the cursor, a placeholder meanwhile', async () => {
    let answer: (response: Response) => void = () => undefined;
    // jsdom files do not cross Node's `Request`: the server tests check what is sent.
    const { wrapper, value, uploading, api } = mountWithFiles('Before\nAfter', GITLAB, {
      [UPLOADS]: () => new Promise((resolve) => (answer = resolve)),
    });
    textarea(wrapper).element.setSelectionRange(6, 6);

    expect(wrapper.get('[data-testid="markdown-attach"]').text()).toBe('Attach files');
    await choose(wrapper, [new File(['png'], 'shot.png', { type: 'image/png' })]);
    await vi.waitFor(() => expect(api.requests).toEqual([UPLOADS]));

    expect(value.value).toBe('Before\n[Uploading shot.png…]()\nAfter');
    expect(uploading.value).toBe(true);
    expect(wrapper.get('[data-testid="markdown-files-hint"]').text()).toBe('Uploading 1 file…');

    answer(
      Response.json(
        {
          file: {
            name: 'shot.png',
            url: 'u',
            uploadsUrl: 'https://gitlab.example.com/-/project/7',
            markdown: '![shot](/uploads/abc/shot.png)',
          },
        },
        { status: 201 },
      ),
    );
    await api.idle();
    await flushPromises();
    expect(value.value).toBe('Before\n![shot](/uploads/abc/shot.png)\nAfter');
    expect(uploading.value).toBe(false);
    wrapper.unmount();
  });

  it('uploads pasted files, and removes the placeholder of a file the server refused', async () => {
    let count = 0;
    const { wrapper, value, api } = mountWithFiles('', GITLAB, {
      // The uploads start in the order of the files: notes.txt, then empty.txt.
      [UPLOADS]: () =>
        ++count === 1
          ? Response.json(
              {
                file: {
                  name: 'notes.txt',
                  url: 'u',
                  uploadsUrl: 'https://gitlab.example.com/-/project/7',
                  markdown: '[notes.txt](/uploads/1/x)',
                },
              },
              { status: 201 },
            )
          : Response.json(
              { error: { code: 'invalid-file', message: 'The file "empty.txt" is empty.' } },
              { status: 422 },
            ),
    });
    const paste = new Event('paste', { bubbles: true, cancelable: true });
    Object.defineProperty(paste, 'clipboardData', {
      value: {
        types: ['Files'],
        files: [new File(['a'], 'notes.txt'), new File([], 'empty.txt')],
      },
    });
    textarea(wrapper).element.dispatchEvent(paste);
    await vi.waitFor(() => expect(api.requests).toHaveLength(2));
    await api.idle();
    await flushPromises();

    expect(paste.defaultPrevented).toBe(true);
    expect(value.value).toBe('[notes.txt](/uploads/1/x)\n');
    expect(wrapper.get('[data-testid="markdown-upload-errors"]').text()).toBe(
      'Could not upload empty.txt: The file "empty.txt" is empty.',
    );
    wrapper.unmount();
  });

  it('puts files with the same name where they were pasted, whatever order they finish in', async () => {
    const answers: ((response: Response) => void)[] = [];
    const { wrapper, value, api } = mountWithFiles('', GITLAB, {
      [UPLOADS]: () => new Promise((resolve) => answers.push(resolve)),
    });
    const paste = (): void => {
      const event = new Event('paste', { bubbles: true, cancelable: true });
      Object.defineProperty(event, 'clipboardData', {
        value: { types: ['Files'], files: [new File(['png'], 'image.png')] },
      });
      textarea(wrapper).element.dispatchEvent(event);
    };
    const stored = (markdown: string) =>
      Response.json(
        {
          file: {
            name: 'image.png',
            url: 'u',
            uploadsUrl: 'https://gitlab.example.com/-/project/7',
            markdown,
          },
        },
        { status: 201 },
      );

    paste();
    await vi.waitFor(() => expect(api.requests).toHaveLength(1));
    paste();
    await vi.waitFor(() => expect(api.requests).toHaveLength(2));
    expect(value.value).toBe('[Uploading image.png…]()\n[Uploading image.png (2)…]()\n');

    answers[1]?.(stored('![second](/uploads/2/image.png)'));
    await flushPromises();
    answers[0]?.(stored('![first](/uploads/1/image.png)'));
    await api.idle();
    await flushPromises();

    expect(value.value).toBe('![first](/uploads/1/image.png)\n![second](/uploads/2/image.png)\n');
    wrapper.unmount();
  });

  it('leaves a paste of text alone', async () => {
    const { wrapper, api } = mountWithFiles('', GITLAB);
    const paste = new Event('paste', { bubbles: true, cancelable: true });
    Object.defineProperty(paste, 'clipboardData', { value: { types: ['text/plain'], files: [] } });
    textarea(wrapper).element.dispatchEvent(paste);
    await flushPromises();
    expect(paste.defaultPrevented).toBe(false);
    expect(api.requests).toEqual([]);
    wrapper.unmount();
  });

  it('pastes text copied from an office app as text, not its picture, on GitLab and GitHub', async () => {
    for (const repo of [GITLAB, GITHUB]) {
      const { wrapper, api } = mountWithFiles('', repo);
      // Excel, Word or Numbers: the text, its HTML or RTF, and a picture of it.
      for (const types of [
        ['text/plain', 'text/html', 'Files'],
        ['text/plain', 'text/rtf', 'Files'],
      ]) {
        const paste = new Event('paste', { bubbles: true, cancelable: true });
        Object.defineProperty(paste, 'clipboardData', {
          value: { types, files: [new File(['png'], 'image.png')] },
        });
        textarea(wrapper).element.dispatchEvent(paste);
        await flushPromises();
        expect(paste.defaultPrevented).toBe(false);
      }
      expect(api.requests).toEqual([]);
      expect(wrapper.get('[data-testid="markdown-files-hint"]').attributes('role')).toBeUndefined();
      wrapper.unmount();
    }
  });

  it('on GitHub, links to the issue instead of uploading, and points at it when files are dropped', async () => {
    const issue = 'https://github.com/acme/api/issues/7';
    const { wrapper, value, api } = mountWithFiles('Text', GITHUB, {}, issue);

    expect(wrapper.find('[data-testid="markdown-attach"]').exists()).toBe(false);
    const hint = wrapper.get('[data-testid="markdown-files-hint"]');
    expect(hint.text()).toBe(
      'GitHub has no API to upload files: add them on GitHub, by dragging them into the issue description.',
    );
    expect(wrapper.get('[data-testid="markdown-forge-link"]').attributes()).toMatchObject({
      href: issue,
      target: '_blank',
    });
    expect(hint.attributes('role')).toBeUndefined();

    const drop = new Event('drop', { bubbles: true, cancelable: true });
    Object.defineProperty(drop, 'dataTransfer', { value: { files: [new File(['a'], 'a.png')] } });
    textarea(wrapper).element.dispatchEvent(drop);
    await flushPromises();

    expect(drop.defaultPrevented).toBe(true);
    expect(value.value).toBe('Text');
    expect(api.requests).toEqual([]);
    expect(wrapper.get('[data-testid="markdown-files-hint"]').attributes('role')).toBe('status');
    wrapper.unmount();
  });

  it('on GitHub, points at the hint as soon as files are dragged over, refusing the drop', async () => {
    const { wrapper } = mountWithFiles('Text', GITHUB, {}, 'https://github.com/acme/api/issues/7');
    const transfer = { types: ['Files'], dropEffect: 'copy' };
    const dragover = new Event('dragover', { bubbles: true, cancelable: true });
    Object.defineProperty(dragover, 'dataTransfer', { value: transfer });
    textarea(wrapper).element.dispatchEvent(dragover);
    await flushPromises();

    // Cancelled, so that the browser does not open the file; `none` refuses the drop.
    expect(dragover.defaultPrevented).toBe(true);
    expect(transfer.dropEffect).toBe('none');
    expect(wrapper.get('[data-testid="markdown-files-hint"]').attributes('role')).toBe('status');
    wrapper.unmount();
  });

  it('gives uploading back to false when closed while files upload', async () => {
    const { wrapper, uploading, api } = mountWithFiles('', GITLAB, {
      [UPLOADS]: () => new Promise<Response>(() => undefined),
    });
    await choose(wrapper, [new File(['png'], 'shot.png')]);
    await vi.waitFor(() => expect(api.requests).toEqual([UPLOADS]));
    expect(uploading.value).toBe(true);

    wrapper.unmount();
    expect(uploading.value).toBe(false);
  });

  it('on GitHub without an issue yet, says to add files once the task is created', () => {
    const { wrapper } = mountWithFiles('', GITHUB);
    expect(wrapper.get('[data-testid="markdown-files-hint"]').text()).toBe(
      'GitHub has no API to upload files: add them on GitHub once the task is created.',
    );
    wrapper.unmount();
  });

  it('offers no files without a repository', () => {
    const { wrapper } = mountEditor('');
    expect(wrapper.find('[data-testid="markdown-attach"]').exists()).toBe(false);
    expect(wrapper.find('[data-testid="markdown-files-hint"]').exists()).toBe(false);
    wrapper.unmount();
  });
});
