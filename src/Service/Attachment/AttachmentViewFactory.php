<?php

namespace App\Service\Attachment;

use App\Dto\AttachmentView;
use App\Entity\Attachment;
use App\Service\Developer\DeveloperViewFactory;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Builds the attachment JSON (App\Dto\AttachmentView): the single place shaping an attachment
 * for the API (task attachments, and comment attachments in TASK 030). The URL is the
 * download route; dates are ISO 8601 in UTC with milliseconds, like tasks.
 */
final class AttachmentViewFactory
{
    private const string DATE_FORMAT = \DateTimeInterface::RFC3339_EXTENDED;

    public function __construct(
        private readonly DeveloperViewFactory $developerViews,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function create(Attachment $attachment): AttachmentView
    {
        $id = (int) $attachment->getId();

        return new AttachmentView(
            id: $id,
            originalName: $attachment->getOriginalName(),
            mimeType: $attachment->getMimeType(),
            size: $attachment->getSize(),
            context: $attachment->getContext()->value,
            uploadedBy: $this->developerViews->createSummary($attachment->getUploadedBy()),
            createdAt: $attachment->getCreatedAt()->setTimezone(new \DateTimeZone('UTC'))->format(self::DATE_FORMAT),
            url: $this->urlGenerator->generate('api_attachment_download', ['id' => $id]),
        );
    }

    /**
     * @param iterable<Attachment> $attachments
     *
     * @return list<AttachmentView>
     */
    public function createList(iterable $attachments): array
    {
        $views = [];
        foreach ($attachments as $attachment) {
            $views[] = $this->create($attachment);
        }

        return $views;
    }
}
