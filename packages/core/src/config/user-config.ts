import { randomBytes } from 'node:crypto';
import { mkdir, readFile, rename, rm, writeFile } from 'node:fs/promises';
import { homedir } from 'node:os';
import path from 'node:path';
import { z } from 'zod';
import { FORGE_KINDS, type RepoRef } from '../domain/types.js';

/*
 * The user configuration: the only local state of KanbAI, the list of followed repositories.
 *
 * ```json
 * { "version": 1, "repos": [{ "forge": "github", "host": "github.com", "path": "acme/api" }] }
 * ```
 */

const repoRefSchema = z.strictObject({
  forge: z.enum(FORGE_KINDS),
  host: z.string().trim().min(1),
  path: z.string().trim().min(1),
});

const userConfigSchema = z.strictObject({
  version: z.literal(1),
  repos: z.array(repoRefSchema),
});

/** Content of the user configuration file. */
export interface UserConfig {
  readonly version: 1;
  readonly repos: readonly RepoRef[];
}

/** Configuration used when the file does not exist yet: no followed repository. */
export function emptyUserConfig(): UserConfig {
  return { version: 1, repos: [] };
}

/** The configuration file cannot be read: invalid JSON, invalid content, or a file system error. */
export class UserConfigError extends Error {
  override readonly name: string = 'UserConfigError';
  /** Absolute path of the configuration file. */
  readonly filePath: string;

  constructor(message: string, filePath: string, cause?: unknown) {
    super(message, cause === undefined ? undefined : { cause });
    this.filePath = filePath;
  }
}

/** What `resolveUserConfigPath` reads from the process. Every field defaults to the real one. */
export interface UserConfigPathContext {
  readonly env?: Readonly<Record<string, string | undefined>>;
  readonly platform?: NodeJS.Platform;
  readonly homeDir?: string;
}

/**
 * Path of the configuration file: `KANBAI_CONFIG` when set; on Windows
 * `%APPDATA%\kanbai\config.json`; elsewhere `$XDG_CONFIG_HOME/kanbai/config.json`, else
 * `~/.config/kanbai/config.json`. A relative `XDG_CONFIG_HOME` is ignored, as the XDG
 * specification requires.
 */
export function resolveUserConfigPath(context: UserConfigPathContext = {}): string {
  const env = context.env ?? process.env;
  const platform = context.platform ?? process.platform;
  const pathApi = platform === 'win32' ? path.win32 : path.posix;
  const home = context.homeDir ?? homedir();

  const override = env.KANBAI_CONFIG?.trim();
  if (override) {
    return pathApi.resolve(override);
  }
  if (platform === 'win32') {
    const appData = env.APPDATA?.trim() || pathApi.join(home, 'AppData', 'Roaming');
    return pathApi.join(appData, 'kanbai', 'config.json');
  }
  const xdg = env.XDG_CONFIG_HOME?.trim();
  const configHome = xdg && pathApi.isAbsolute(xdg) ? xdg : pathApi.join(home, '.config');
  return pathApi.join(configHome, 'kanbai', 'config.json');
}

/**
 * Reads the configuration file. A missing file is an empty configuration. Throws
 * `UserConfigError`, whose message names the file, when it is not valid JSON or not a valid
 * configuration.
 */
export async function readUserConfig(filePath: string): Promise<UserConfig> {
  let text: string;
  try {
    text = await readFile(filePath, 'utf8');
  } catch (error) {
    if (isErrnoException(error) && error.code === 'ENOENT') {
      return emptyUserConfig();
    }
    throw new UserConfigError(
      `Cannot read the KanbAI configuration file ${filePath}: ${errorMessage(error)}`,
      filePath,
      error,
    );
  }

  let data: unknown;
  try {
    data = JSON.parse(text.charCodeAt(0) === 0xfeff ? text.slice(1) : text);
  } catch (error) {
    throw new UserConfigError(
      `The KanbAI configuration file ${filePath} is not valid JSON: ${errorMessage(error)}. Fix or delete it.`,
      filePath,
      error,
    );
  }

  const result = userConfigSchema.safeParse(data);
  if (!result.success) {
    const problems = result.error.issues
      .map(
        (issue) => `${issue.path.length === 0 ? '(root)' : issue.path.join('.')}: ${issue.message}`,
      )
      .join('; ');
    throw new UserConfigError(
      `The KanbAI configuration file ${filePath} is invalid: ${problems}. Fix or delete it.`,
      filePath,
    );
  }
  return result.data;
}

/**
 * Writes the configuration file atomically: the content goes to a temporary file next to it,
 * which is then renamed over the file, so a reader never sees a partial file. Creates the
 * directory when it is missing.
 */
export async function writeUserConfig(filePath: string, config: UserConfig): Promise<void> {
  const content = `${JSON.stringify(userConfigSchema.parse(config), null, 2)}\n`;
  const directory = path.dirname(filePath);
  const tempPath = path.join(
    directory,
    `.${path.basename(filePath)}.${process.pid}.${randomBytes(6).toString('hex')}.tmp`,
  );
  try {
    await mkdir(directory, { recursive: true });
    await writeFile(tempPath, content, { encoding: 'utf8', flag: 'wx' });
    await rename(tempPath, filePath);
  } catch (error) {
    await rm(tempPath, { force: true });
    throw new UserConfigError(
      `Cannot write the KanbAI configuration file ${filePath}: ${errorMessage(error)}`,
      filePath,
      error,
    );
  }
}

/** Where the services read and write the user configuration. */
export interface UserConfigStore {
  read(): Promise<UserConfig>;
  write(config: UserConfig): Promise<void>;
}

/** A store backed by the configuration file at `filePath` (see `resolveUserConfigPath`). */
export function createFileUserConfigStore(filePath: string): UserConfigStore {
  return {
    read: () => readUserConfig(filePath),
    write: (config) => writeUserConfig(filePath, config),
  };
}

function isErrnoException(error: unknown): error is NodeJS.ErrnoException {
  return error instanceof Error && 'code' in error;
}

function errorMessage(error: unknown): string {
  return error instanceof Error ? error.message : String(error);
}
