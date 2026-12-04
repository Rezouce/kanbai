import type { Command } from 'commander';

/**
 * Makes `--<name>` and `--no-<name>` of `command` exclusive. Commander keeps the last one
 * silently, and `Option.conflicts` cannot tell them apart: both write the same attribute.
 * The second one given fails like any other conflict (exit code 2).
 */
export function exclusiveNegation(command: Command, name: string): Command {
  const seen = new Set<string>();
  for (const flag of [name, `no-${name}`]) {
    command.on(`option:${flag}`, () => {
      seen.add(flag);
      if (seen.size < 2) return;
      const [positive, negative] = [name, `no-${name}`].map(
        (key) => command.options.find((option) => option.name() === key)?.flags ?? `--${key}`,
      );
      command.error(`error: option '${positive}' cannot be used with option '${negative}'`, {
        code: 'commander.conflictingOption',
      });
    });
  }
  return command;
}
