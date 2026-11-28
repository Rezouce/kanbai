import { describeForgeContract } from '@kanbai/core/test/forge-contract';
import { loadFixture, recordedFetch } from '../../test/recorded-fetch.js';
import { createGitLabClient } from './client.js';

// The contract world on a self-managed host, served from recorded GitLab responses.
const world = loadFixture('gitlab/contract-world.json');

describeForgeContract('GitLab adapter', {
  createClient: () =>
    createGitLabClient({
      host: 'gitlab.example.com',
      getToken: () => Promise.resolve('test-token'),
      fetch: recordedFetch('https://gitlab.example.com/api/v4', world),
    }),
  // Comment ids carry the issue number: `<iid>:<note id>`. This one is recorded as a 404.
  missingCommentId: '1:999999',
});
