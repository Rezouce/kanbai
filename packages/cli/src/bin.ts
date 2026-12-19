#!/usr/bin/env node
import { readVersion, runCli } from './index.js';

// A caller that closed stderr (`kanbai serve | head`, a launcher that only reads the URL) makes a
// late write fail with EPIPE: the server keeps running, the text is lost.
process.stderr.on('error', () => {});

process.exitCode = await runCli(
  process.argv.slice(2),
  {
    stdout: (text) => process.stdout.write(text),
    stderr: (text) => process.stderr.write(text),
    env: process.env,
    cwd: process.cwd(),
  },
  readVersion(),
);
