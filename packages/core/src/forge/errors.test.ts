import { describe, expect, it } from 'vitest';
import {
  ForgeAuthError,
  ForgeError,
  ForgeNotFoundError,
  ForgePermissionError,
  ForgeRateLimitError,
} from './errors.js';

const context = { forge: 'gitlab', host: 'gitlab.example.com' } as const;

describe('forge errors', () => {
  it('carry the forge, host and HTTP status, and are all ForgeErrors', () => {
    const errors = [
      new ForgeError('Server error.', { ...context, status: 500 }),
      new ForgeAuthError('Token refused.', { ...context, status: 401 }),
      new ForgeNotFoundError('Repository not found.', { ...context, status: 404 }),
      new ForgePermissionError('Not allowed.', { ...context, status: 403 }),
      new ForgeRateLimitError('Rate limit reached.', {
        ...context,
        status: 429,
        resetAt: '2026-11-28T10:00:00Z',
      }),
    ];
    expect(errors.map((error) => [error.name, error.status])).toEqual([
      ['ForgeError', 500],
      ['ForgeAuthError', 401],
      ['ForgeNotFoundError', 404],
      ['ForgePermissionError', 403],
      ['ForgeRateLimitError', 429],
    ]);
    for (const error of errors) {
      expect(error).toBeInstanceOf(ForgeError);
      expect(error).toBeInstanceOf(Error);
      expect(error).toMatchObject(context);
    }
    expect(errors[4]).toMatchObject({ resetAt: '2026-11-28T10:00:00Z' });
    expect(errors[3]).not.toBeInstanceOf(ForgeAuthError);
  });

  it('keeps the cause, and a null status when there was no response', () => {
    const cause = new TypeError('fetch failed');
    const error = new ForgeError('Cannot reach gitlab.example.com.', {
      ...context,
      status: null,
      cause,
    });
    expect(error.status).toBeNull();
    expect(error.cause).toBe(cause);
    expect(new ForgeError('x', { ...context, status: 500 })).not.toHaveProperty('cause');
  });
});
