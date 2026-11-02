<?php

namespace App\Service\Developer;

use App\Dto\DeveloperView;
use App\Entity\Developer;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Builds DeveloperView: exposes the avatar as its API URL (/api/developers/{id}/avatar),
 * never as the storage reference.
 */
final class DeveloperViewFactory
{
    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function create(Developer $developer): DeveloperView
    {
        $avatarUrl = null === $developer->getAvatar() || null === $developer->getId()
            ? null
            : $this->urlGenerator->generate('api_developer_avatar', ['id' => $developer->getId()]);

        return DeveloperView::fromDeveloper($developer, $avatarUrl);
    }
}
