import { describe, expect, it } from 'vitest';
import { PRODUCT_NAME } from './index.js';

describe('@kanbai/core', () => {
  it('exposes the product name', () => {
    expect(PRODUCT_NAME).toBe('KanbAI');
  });
});
