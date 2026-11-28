import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { ApiError } from '../../api.js';
import ErrorBanner from './ErrorBanner.vue';

describe('ErrorBanner', () => {
  it('shows the exact login command of a forge authentication error (401)', async () => {
    const response = Response.json(
      {
        error: {
          code: 'forge-auth',
          message: 'The GitHub token of github.com was refused.',
          details: { login: 'gh auth login --hostname github.com' },
        },
      },
      { status: 401 },
    );
    const error = await ApiError.fromResponse(response);

    const wrapper = mount(ErrorBanner, { props: { error } });

    expect(wrapper.get('[role="alert"]').text()).toContain(
      'The GitHub token of github.com was refused.',
    );
    const hint = wrapper.get('[data-testid="error-login-hint"]');
    expect(hint.text()).toContain('Log in to the forge in a terminal, then press Refresh');
    expect(hint.get('code').text()).toBe('gh auth login --hostname github.com');
  });

  it('gives the generic login hint when a 401 carries no command', () => {
    const error = new ApiError(401, 'forge-auth', 'The gh command is not installed.', {
      forge: 'github',
      host: 'github.com',
      reason: 'cli-missing',
    });

    const wrapper = mount(ErrorBanner, { props: { error } });

    const hint = wrapper.get('[data-testid="error-login-hint"]');
    expect(hint.text()).toContain('gh auth login');
    expect(hint.text()).toContain('glab auth login');
  });

  it('shows no login hint for other errors', () => {
    const error = new ApiError(502, 'forge-error', 'GitHub answered 500.');

    const wrapper = mount(ErrorBanner, { props: { error, title: 'Refresh failed.' } });

    expect(wrapper.text()).toBe('Refresh failed. GitHub answered 500.');
    expect(wrapper.find('[data-testid="error-login-hint"]').exists()).toBe(false);
  });
});
