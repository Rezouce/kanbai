import { dirname, join } from 'node:path';
import { UsageError } from './errors.js';
import { type FileSystem, fsErrorCode } from './fs.js';

/** Content of the configuration file (`kanbai config set`). */
export interface StoredConfig {
  url?: string;
  token?: string;
}

/** Resolved server URL (base URL of the application) and personal MCP token. */
export interface Connection {
  url: string;
  token: string;
}

export type ValueSource = 'option' | 'env' | 'file';

export interface ResolvedValue {
  value: string;
  source: ValueSource;
}

/** Where the environment comes from; injectable for the tests. */
export interface ConfigEnvironment {
  env: Readonly<Record<string, string | undefined>>;
  platform: NodeJS.Platform;
  homedir: string;
}

/**
 * Path of the configuration file: `$XDG_CONFIG_HOME/kanbai/config.json` when XDG_CONFIG_HOME is set,
 * otherwise `%APPDATA%\kanbai\config.json` on Windows and `~/.config/kanbai/config.json` elsewhere.
 */
export function configFilePath({ env, platform, homedir }: ConfigEnvironment): string {
  const xdg = env.XDG_CONFIG_HOME?.trim();
  if (xdg) {
    return join(xdg, 'kanbai', 'config.json');
  }
  if (platform === 'win32') {
    return join(env.APPDATA?.trim() || join(homedir, 'AppData', 'Roaming'), 'kanbai', 'config.json');
  }

  return join(homedir, '.config', 'kanbai', 'config.json');
}

/** Reads the configuration file; a missing file is an empty configuration. */
export async function readConfigFile(fs: FileSystem, path: string): Promise<StoredConfig> {
  let content: Buffer;
  try {
    content = await fs.readFile(path);
  } catch (error) {
    if (fsErrorCode(error) === 'ENOENT') {
      return {};
    }
    throw new UsageError(`Cannot read the configuration file ${path}.`);
  }

  let data: unknown;
  try {
    data = JSON.parse(content.toString('utf8'));
  } catch {
    throw new UsageError(`Invalid configuration file ${path}: not JSON. Run kanbai config set again.`);
  }
  if (typeof data !== 'object' || data === null || Array.isArray(data)) {
    throw new UsageError(`Invalid configuration file ${path}: not a JSON object. Run kanbai config set again.`);
  }

  const config: StoredConfig = {};
  const { url, token } = data as Record<string, unknown>;
  if (typeof url === 'string' && url !== '') {
    config.url = url;
  }
  if (typeof token === 'string' && token !== '') {
    config.token = token;
  }

  return config;
}

/** Writes the configuration file, readable by its owner only (0600, directory 0700) outside Windows. */
export async function writeConfigFile(
  fs: FileSystem,
  path: string,
  config: StoredConfig,
  platform: NodeJS.Platform,
): Promise<void> {
  const restrict = platform !== 'win32';
  try {
    await fs.mkdir(dirname(path), restrict ? { recursive: true, mode: 0o700 } : { recursive: true });
    await fs.writeFile(path, `${JSON.stringify(config, null, 2)}\n`, restrict ? { mode: 0o600 } : {});
    if (restrict) {
      // The mode of writeFile only applies on creation: restrict an existing file too.
      await fs.chmod(path, 0o600);
    }
  } catch {
    throw new UsageError(`Cannot write the configuration file ${path}.`);
  }
}

/** Checks and normalizes a server URL: http(s), no query or fragment, trailing slashes removed. */
export function normalizeServerUrl(url: string): string {
  let parsed: URL;
  try {
    parsed = new URL(url.trim());
  } catch {
    throw new UsageError(`Invalid server URL "${url}": expected the base URL of Kanbai, e.g. https://kanbai.internal.`);
  }
  if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
    throw new UsageError(`Invalid server URL "${url}": only http and https are supported.`);
  }
  if (parsed.search !== '' || parsed.hash !== '' || parsed.username !== '' || parsed.password !== '') {
    throw new UsageError(`Invalid server URL "${url}": no credentials, query string or fragment.`);
  }

  return parsed.toString().replace(/\/+$/, '');
}

/** URL of the MCP endpoint for a base URL of the application: `<url>/mcp`. */
export function mcpEndpoint(url: string): string {
  return `${normalizeServerUrl(url)}/mcp`;
}

/** Masks a token for display: only its last 4 characters are shown (none when it is that short). */
export function maskToken(token: string): string {
  return token.length > 8 ? `****${token.slice(-4)}` : '****';
}

/** Picks the first defined, non-blank value: option > environment > file. */
export function resolveValue(
  option: string | undefined,
  env: string | undefined,
  file: string | undefined,
): ResolvedValue | undefined {
  if (option !== undefined && option.trim() !== '') {
    return { value: option.trim(), source: 'option' };
  }
  if (env !== undefined && env.trim() !== '') {
    return { value: env.trim(), source: 'env' };
  }
  if (file !== undefined && file.trim() !== '') {
    return { value: file.trim(), source: 'file' };
  }

  return undefined;
}

export interface ConnectionOptions {
  url?: string;
  token?: string;
}

/**
 * Resolves the server URL and the token: `--url`/`--token` option, then `KANBAI_URL`/`KANBAI_TOKEN`,
 * then the configuration file. Missing value: UsageError (code 2).
 */
export async function resolveConnection(
  options: ConnectionOptions,
  environment: ConfigEnvironment,
  fs: FileSystem,
): Promise<Connection> {
  const { url, token } = await resolveSettings(options, environment, fs);
  if (url === undefined) {
    throw new UsageError(
      'No Kanbai server URL configured: use --url, the KANBAI_URL environment variable or kanbai config set --url <url>.',
    );
  }
  if (token === undefined) {
    throw new UsageError(
      'No MCP token configured: use --token, the KANBAI_TOKEN environment variable or kanbai config set --token <token>.',
    );
  }

  return { url: normalizeServerUrl(url.value), token: token.value };
}

export interface ResolvedSettings {
  url?: ResolvedValue;
  token?: ResolvedValue;
  configFile: string;
}

/** Resolves each setting with its source, without requiring them (used by `kanbai config show`). */
export async function resolveSettings(
  options: ConnectionOptions,
  environment: ConfigEnvironment,
  fs: FileSystem,
): Promise<ResolvedSettings> {
  const configFile = configFilePath(environment);
  const needsFile =
    resolveValue(options.url, environment.env.KANBAI_URL, undefined) === undefined ||
    resolveValue(options.token, environment.env.KANBAI_TOKEN, undefined) === undefined;
  const stored = needsFile ? await readConfigFile(fs, configFile) : {};
  const settings: ResolvedSettings = { configFile };
  const url = resolveValue(options.url, environment.env.KANBAI_URL, stored.url);
  const token = resolveValue(options.token, environment.env.KANBAI_TOKEN, stored.token);
  if (url !== undefined) {
    settings.url = url;
  }
  if (token !== undefined) {
    settings.token = token;
  }

  return settings;
}
