/** A TipTap/ProseMirror JSON document ({type: 'doc', content: [...]}); null = empty. */
export type RichTextDocument = Record<string, unknown>

export interface Reference {
  id: number
  name: string
}

export interface DeveloperSummary {
  id: number
  name: string
  avatar: string | null
}

/** The task JSON of the API (App\Dto\TaskView). */
export interface Task {
  id: number
  title: string
  description: RichTextDocument | null
  dod: RichTextDocument | null
  project: Reference
  team: Reference
  type: Reference
  storyPoints: number | null
  status: 'todo' | 'in_progress' | 'done'
  backlogPosition: number
  blocked: boolean
  readyForWork: boolean
  approvalCount: number
  requiredApprovals: number | null
  creator: DeveloperSummary
  assignees: DeveloperSummary[]
  createdAt: string
  updatedAt: string
}

/** Partial update: an absent key is unchanged, null clears description / dod. */
export interface TaskPatch {
  title?: string
  description?: RichTextDocument | null
  dod?: RichTextDocument | null
}

/**
 * PATCH /api/tasks/{id} with only the given keys; resolves with the task detail.
 * Throws on a non-2xx response (the API message, {"error"}, when there is one).
 */
export async function updateTask(id: number, patch: TaskPatch): Promise<Task> {
  const response = await fetch(`/api/tasks/${id}`, {
    method: 'PATCH',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify(patch),
  })

  if (!response.ok) {
    let message = `Task update failed with HTTP ${response.status}`
    try {
      const body = (await response.json()) as { error?: unknown }
      if (typeof body.error === 'string' && body.error !== '') {
        message = body.error
      }
    } catch {
      // Not JSON: keep the generic message.
    }
    throw new Error(message)
  }

  return (await response.json()) as Task
}
