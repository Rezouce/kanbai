<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/task-types and PATCH /api/task-types/{id}: {"name"}. Any other field
 * (e.g. "deleted") is not mapped, hence ignored. Trimmed by the service.
 */
final readonly class TaskTypeRequest
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 255, normalizer: 'trim')]
        public string $name = '',
    ) {
    }
}
