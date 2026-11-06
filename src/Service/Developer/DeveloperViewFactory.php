<?php

namespace App\Service\Developer;

use App\Dto\DeveloperStatusView;
use App\Dto\DeveloperSummaryView;
use App\Dto\DeveloperView;
use App\Entity\Developer;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Builds DeveloperView / DeveloperStatusView / DeveloperSummaryView: exposes the avatar as its API URL
 * (/api/developers/{id}/avatar), never as the storage reference.
 */
final class DeveloperViewFactory
{
    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function create(Developer $developer): DeveloperView
    {
        return DeveloperView::fromDeveloper($developer, $this->avatarUrl($developer));
    }

    public function createWithStatus(Developer $developer): DeveloperStatusView
    {
        return DeveloperStatusView::fromDeveloper($developer, $this->avatarUrl($developer));
    }

    /** Compact {"id", "name", "avatar"} shape embedded in other views (task creator, assignees...). */
    public function createSummary(Developer $developer): DeveloperSummaryView
    {
        return DeveloperSummaryView::fromDeveloper($developer, $this->avatarUrl($developer));
    }

    private function avatarUrl(Developer $developer): ?string
    {
        return null === $developer->getAvatar() || null === $developer->getId()
            ? null
            : $this->urlGenerator->generate('api_developer_avatar', [
                'id' => $developer->getId(),
                // Cache-buster derived from the stored reference (random key, new on each replacement).
                'v' => substr(hash('sha256', $developer->getAvatar()), 0, 12),
            ]);
    }
}
