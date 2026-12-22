import { ApiError } from '../../api.js';
import type { useApi } from '../../composables/useApi.js';
import { assigneesOf, taskEndpoint, taskParam, type TaskBody, type TaskDetail } from './task.js';

export function useResumableStart(send: ReturnType<typeof useApi>['send']) {
  // A start that failed on the forge may have set In progress without assigning anyone.
  const failedStarts = new Set<string>();

  return async (task: Pick<TaskDetail, 'ref' | 'repo' | 'number'>): Promise<TaskBody> => {
    const post = (json: { alreadyStarted?: true }) =>
      send((api) => taskEndpoint(api).start.$post({ param: taskParam(task), json }));
    const postOrFinish = async () => {
      try {
        return await post({});
      } catch (failure) {
        const leftHalfWay =
          failedStarts.has(task.ref) &&
          failure instanceof ApiError &&
          failure.code === 'already-in-progress' &&
          assigneesOf(failure.details).length === 0;
        if (!leftHalfWay) throw failure;
        return post({ alreadyStarted: true });
      }
    };
    try {
      const body = await postOrFinish();
      failedStarts.delete(task.ref);
      return body;
    } catch (failure) {
      if (failure instanceof ApiError && failure.status === 409) failedStarts.delete(task.ref);
      else failedStarts.add(task.ref);
      throw failure;
    }
  };
}
