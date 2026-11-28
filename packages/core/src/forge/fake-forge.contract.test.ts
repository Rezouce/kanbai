import { contractSeed, describeForgeContract } from '../../test/forge-contract.js';
import { createFakeForge } from './fake-forge.js';

describeForgeContract('fake forge (GitHub)', {
  createClient: () => createFakeForge(contractSeed('github', 'github.com')),
  readsBackWrites: true,
});

describeForgeContract('fake forge (GitLab)', {
  createClient: () => createFakeForge(contractSeed('gitlab', 'gitlab.com')),
  readsBackWrites: true,
});
