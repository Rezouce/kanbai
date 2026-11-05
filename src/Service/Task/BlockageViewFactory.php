<?php

namespace App\Service\Task;

use App\Entity\Blockage;
use App\Service\Developer\DeveloperViewFactory;
use App\Service\Sprint\SprintOccurrenceViewFactory;

/**
 * Blockage JSON {"id", "comment", "blockedAt", "blockedBy", "unblockedAt", "unblockedBy"}, shared by
 * the task history and the task detail.
 */
final class BlockageViewFactory
{
    public function __construct(
        private readonly DeveloperViewFactory $developerViews,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function create(Blockage $blockage): array
    {
        $unblockedBy = $blockage->getUnblockedBy();

        return [
            'id' => $blockage->getId(),
            'comment' => $blockage->getComment(),
            'blockedAt' => SprintOccurrenceViewFactory::formatDate($blockage->getBlockedAt()),
            'blockedBy' => $this->developerViews->createSummary($blockage->getBlockedBy()),
            'unblockedAt' => SprintOccurrenceViewFactory::formatDate($blockage->getUnblockedAt()),
            'unblockedBy' => null === $unblockedBy ? null : $this->developerViews->createSummary($unblockedBy),
        ];
    }
}
