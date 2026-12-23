import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import MarkdownView from './MarkdownView.vue';

describe('MarkdownView', () => {
  it('shows the issue content sanitized, with its URLs resolved against the issue', () => {
    const wrapper = mount(MarkdownView, {
      props: {
        source: '**Steps** <img src=x onerror=alert(1)>\n\n![shot](/uploads/abc/shot.png)',
        baseUrl: 'https://gitlab.example.com/group/web/-/issues/7',
        uploadsUrl: 'https://gitlab.example.com/-/project/31',
      },
    });

    const view = wrapper.get('[data-testid="markdown-view"]');
    expect(view.get('strong').text()).toBe('Steps');
    expect(view.html()).not.toContain('onerror');
    expect(view.findAll('img').map((img) => img.attributes('src'))).toEqual([
      'https://gitlab.example.com/group/web/-/raw/HEAD/x',
      'https://gitlab.example.com/-/project/31/uploads/abc/shot.png',
    ]);
  });

  it('shows a task list as a plain list with `hideCheckboxes`', () => {
    const wrapper = mount(MarkdownView, {
      props: { source: 'Intro\n\n- [x] Tested\n- [ ] Documented', hideCheckboxes: true },
    });

    expect(wrapper.findAll('li').map((item) => item.text())).toEqual(['Tested', 'Documented']);
    expect(wrapper.find('input, [class^="task-list"]').exists()).toBe(false);
  });

  it('shows the empty text for a blank source', () => {
    const wrapper = mount(MarkdownView, {
      props: { source: ' \n\u200B', emptyText: 'No description.' },
    });

    expect(wrapper.find('[data-testid="markdown-view"]').exists()).toBe(false);
    expect(wrapper.get('[data-testid="markdown-empty"]').text()).toBe('No description.');
  });
});
