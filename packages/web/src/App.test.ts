import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import App from './App.vue';

describe('App', () => {
  it('shows the product name', () => {
    const wrapper = mount(App);

    expect(wrapper.get('h1').text()).toBe('KanbAI');
  });
});
