<?php

namespace App\Domain\Attachment;

/**
 * Where an attachment was added. Stored as its value: never change existing values.
 *
 * - Task: attached directly to the task (TASK 029);
 * - Description / Dod: image or file referenced from the task description / DoD;
 * - Comment: image or file referenced from a comment.
 */
enum AttachmentContext: string
{
    case Task = 'task';
    case Description = 'description';
    case Dod = 'dod';
    case Comment = 'comment';
}
