import { describeForgeContract, forgeContractSeed } from '../../test/forge-contract.js';
import { createFakeForge } from './fake-forge.js';

for (const [forge, host, path] of [
  ['github', 'github.com', 'acme/api'],
  ['gitlab', 'gitlab.example.com', 'group/sub/web'],
] as const) {
  describeForgeContract(`fake forge mimicking ${forge}`, () => ({
    client: createFakeForge(forgeContractSeed(forge, host, path)),
    path,
  }));
}
