import { describeForgeContract } from '@kanbai/core/test/forge-contract';
import { gitlabClientWith } from '../../test/gitlab-world.js';

// The contract world on a self-managed host, served from recorded GitLab responses. Recorded
// fixtures answer every read with the world as recorded, so writes are checked on what they
// return (readsBackWrites: false). No case is skipped.
describeForgeContract('GitLab adapter (recorded fixtures)', {
  createClient: () => gitlabClientWith().client,
  // Comment ids carry the issue number: `<iid>:<note id>`. This one is recorded as a 404.
  missingCommentId: '1:999999',
  // A note on merge request !3, through the issue endpoint: issue #3 does not exist.
  pullRequestCommentId: '3:505',
});
