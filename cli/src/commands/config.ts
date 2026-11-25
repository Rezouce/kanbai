import type { Command } from 'commander';
import {
  type ResolvedValue,
  type StoredConfig,
  configFilePath,
  maskToken,
  normalizeServerUrl,
  readConfigFile,
  resolveSettings,
  writeConfigFile,
} from '../config.js';
import type { CommandContext } from '../context.js';
import { UsageError } from '../errors.js';

/** `kanbai config set --url <url> --token <token>` and `kanbai config show`. */
export function registerConfig(config: Command, ctx: CommandContext): void {
  config
    .command('set')
    .description('Save the server URL and/or the MCP token in the configuration file')
    .option('--url <url>', 'base URL of Kanbai, e.g. https://kanbai.internal (the CLI calls <url>/mcp)')
    .option('--token <token>', 'personal MCP token, shown in the account settings')
    .action(async (own: { url?: string; token?: string }) => {
      // --url/--token are also global options: commander may hand them to the program, read both.
      const globals = ctx.globalOptions();
      const options = { url: own.url ?? globals.url, token: own.token ?? globals.token };
      if (options.url === undefined && options.token === undefined) {
        throw new UsageError('Nothing to save: pass --url <url> and/or --token <token>.');
      }
      const path = configFilePath(ctx.environment);
      const stored: StoredConfig = await readConfigFile(ctx.fs, path);
      if (options.url !== undefined) {
        stored.url = normalizeServerUrl(options.url);
      }
      if (options.token !== undefined) {
        const token = options.token.trim();
        if (token === '') {
          throw new UsageError('The MCP token cannot be empty.');
        }
        stored.token = token;
      }
      await writeConfigFile(ctx.fs, path, stored, ctx.environment.platform);

      ctx.output.result(
        undefined,
        () => {
          ctx.output.line(`Configuration saved to ${path}.`);
          ctx.output.line(`URL:   ${stored.url ?? '(not set)'}`);
          ctx.output.line(`Token: ${stored.token !== undefined ? maskToken(stored.token) : '(not set)'}`);
        },
        {
          configFile: path,
          url: stored.url ?? null,
          token: stored.token !== undefined ? maskToken(stored.token) : null,
        },
      );
    });

  config
    .command('show')
    .description('Show the server URL and the masked token in use, with their source')
    .action(async () => {
      const settings = await resolveSettings(ctx.globalOptions(), ctx.environment, ctx.fs);
      const url = settings.url;
      const token = settings.token !== undefined ? { ...settings.token, value: maskToken(settings.token.value) } : undefined;

      ctx.output.result(
        undefined,
        () => {
          ctx.output.line(`Configuration file: ${settings.configFile}`);
          ctx.output.line(`URL:   ${describe(url)}`);
          ctx.output.line(`Token: ${describe(token)}`);
        },
        {
          configFile: settings.configFile,
          url: url?.value ?? null,
          urlSource: url?.source ?? null,
          token: token?.value ?? null,
          tokenSource: token?.source ?? null,
        },
      );
    });
}

function describe(value: ResolvedValue | undefined): string {
  if (value === undefined) {
    return '(not set)';
  }
  const source = { option: 'option', env: 'environment', file: 'configuration file' }[value.source];

  return `${value.value} (from ${source})`;
}
