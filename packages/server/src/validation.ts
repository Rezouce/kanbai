import { zValidator } from '@hono/zod-validator';
import type { ValidationTargets } from 'hono';
import type { z } from 'zod';
import { RequestValidationError } from './errors.js';

/**
 * `zValidator` whose failures are thrown as `RequestValidationError`, so that the error handler
 * answers them like every other error: 400 `invalid-request`, with one issue per problem.
 */
export function validate<Target extends keyof ValidationTargets, Schema extends z.ZodType>(
  target: Target,
  schema: Schema,
) {
  return zValidator(target, schema, (result) => {
    if (!result.success) {
      throw new RequestValidationError(
        result.error.issues.map((issue) => ({
          path: [target, ...issue.path.map(String)].join('.'),
          message: issue.message,
        })),
      );
    }
  });
}
