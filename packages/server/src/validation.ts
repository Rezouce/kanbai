import { zValidator } from '@hono/zod-validator';
import type { ValidationTargets } from 'hono';
import type { z } from 'zod';
import { RequestValidationError } from './errors.js';

/** `application/json`, or a `+json` media type, with any parameters. */
const JSON_CONTENT_TYPE = /^application\/([a-z0-9.+-]+\+)?json(\s*;.*)?$/i;

/**
 * `zValidator` whose failures are thrown as `RequestValidationError`, so that the error handler
 * answers them like every other error: 400 `invalid-request`, with one issue per problem.
 *
 * For `json`, a request without a JSON `Content-Type` is refused too: Hono would otherwise
 * validate an empty object in place of its body, so a form-encoded write would succeed without
 * writing anything.
 */
export function validate<Target extends keyof ValidationTargets, Schema extends z.ZodType>(
  target: Target,
  schema: Schema,
) {
  const validator = zValidator(target, schema, (result) => {
    if (!result.success) {
      throw new RequestValidationError(
        result.error.issues.map((issue) => ({
          path: [target, ...issue.path.map(String)].join('.'),
          message: issue.message,
        })),
      );
    }
  });
  if (target !== 'json') {
    return validator;
  }
  const requireJson: typeof validator = async (c, next) => {
    const contentType = c.req.header('content-type')?.trim() ?? '';
    if (!JSON_CONTENT_TYPE.test(contentType)) {
      throw new RequestValidationError([
        {
          path: 'json',
          message: `Expected a JSON body with Content-Type: application/json, got ${contentType === '' ? 'none' : contentType}`,
        },
      ]);
    }
    return validator(c, next);
  };
  return requireJson;
}
