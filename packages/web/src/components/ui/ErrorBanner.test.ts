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

  it('gives no login hint when logging in would not help (CLI missing)', () => {
    const error = new ApiError(
      401,
      'forge-auth',
      'The gh command is not installed. Install it from https://cli.github.com.',
      { forge: 'github', host: 'github.com', reason: 'cli-missing' },
    );

    const wrapper = mount(ErrorBanner, { props: { error } });

    expect(wrapper.text()).toContain('Install it from https://cli.github.com.');
    expect(wrapper.find('[data-testid="error-login-hint"]').exists()).toBe(false);
  });

  it('gives no login hint when the forge refused the action (403 forge-forbidden)', async () => {
    const response = Response.json(
      {
        error: {
          code: 'forge-forbidden',
          message: 'github.com refused access: your account lacks the permission for this action.',
          details: { forge: 'github', host: 'github.com' },
        },
      },
      { status: 403 },
    );
    const error = await ApiError.fromResponse(response);

    const wrapper = mount(ErrorBanner, { props: { error } });

    expect(wrapper.text()).toContain('your account lacks the permission for this action.');
    expect(wrapper.find('[data-testid="error-login-hint"]').exists()).toBe(false);
  });

  it('shows no login hint for other errors', () => {
    const error = new ApiError(502, 'forge-error', 'GitHub answered 500.');

    const wrapper = mount(ErrorBanner, { props: { error, title: 'Refresh failed.' } });

    expect(wrapper.text()).toBe('Refresh failed. GitHub answered 500.');
    expect(wrapper.find('[data-testid="error-login-hint"]').exists()).toBe(false);
  });
});
