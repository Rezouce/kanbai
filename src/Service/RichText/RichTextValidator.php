<?php

namespace App\Service\RichText;

use App\Domain\Attachment\AttachmentContext;
use App\Domain\RichText\Exception\InvalidRichTextException;
use App\Entity\Comment;
use App\Entity\Task;
use App\Repository\AttachmentRepository;

/**
 * Single source of truth for rich text documents (TipTap/ProseMirror JSON): task description
 * and DoD (TASK 027), comments (TASK 030), MCP writes (TASK 064). See docs/architecture.md,
 * "Rich text".
 *
 * A pure recursive walk over the document (whitelist of node types and marks, safe link
 * URLs, heading levels, integer attachment references), then a single query checking that
 * every referenced attachment belongs to the same task, the same context and, for comments,
 * the same comment. Extra attributes produced by TipTap are tolerated; documents are never
 * rewritten, only accepted or refused.
 */
final class RichTextValidator
{
    /** Node types allowed below the root "doc". */
    private const array NODE_TYPES = [
        'paragraph', 'heading', 'text', 'bulletList', 'orderedList', 'listItem', 'blockquote',
        'codeBlock', 'hardBreak', 'horizontalRule', 'image', 'attachment',
    ];

    private const array MARK_TYPES = ['bold', 'italic', 'underline', 'strike', 'code', 'link'];

    /** Case-insensitive, after trim: http(s) URLs with a host, or mailto. */
    private const string LINK_PATTERN = '~^(?:https?://[^\s/?#]+|mailto:\S)~i';

    public function __construct(
        private readonly AttachmentRepository $attachments,
    ) {
    }

    /**
     * @param array<mixed>|null $document null = empty document, valid
     * @param Comment|null      $comment  the comment owning the document, for AttachmentContext::Comment
     *                                    (null or not yet persisted: no attachment can be referenced)
     *
     * @throws InvalidRichTextException
     */
    public function validate(?array $document, Task $task, AttachmentContext $context, ?Comment $comment = null): void
    {
        if (null === $document) {
            return;
        }

        $field = self::fieldName($context);
        $attachmentIds = [];
        $this->checkRoot($document, $field, $attachmentIds);

        if ([] !== $attachmentIds) {
            $this->checkAttachments(array_values(array_unique($attachmentIds)), $task, $context, $comment, $field);
        }
    }

    /**
     * @param array<mixed> $document
     * @param list<int>    $attachmentIds collected references
     */
    private function checkRoot(array $document, string $field, array &$attachmentIds): void
    {
        if (($document['type'] ?? null) !== 'doc') {
            throw InvalidRichTextException::invalid($field, 'root', 'the root node must be of type "doc"');
        }
        $this->checkContent($document, 'root', $field, $attachmentIds);
    }

    /**
     * @param array<mixed> $node
     * @param list<int>    $attachmentIds
     */
    private function checkContent(array $node, string $path, string $field, array &$attachmentIds): void
    {
        if (!\array_key_exists('content', $node)) {
            return;
        }
        $content = $node['content'];
        if (!\is_array($content) || !array_is_list($content)) {
            throw InvalidRichTextException::invalid($field, $path, '"content" must be a list of nodes');
        }
        foreach ($content as $index => $child) {
            $this->checkNode($child, $path.'.content['.$index.']', $field, $attachmentIds);
        }
    }

    /**
     * @param list<int> $attachmentIds
     */
    private function checkNode(mixed $node, string $path, string $field, array &$attachmentIds): void
    {
        if (!\is_array($node) || array_is_list($node)) {
            throw InvalidRichTextException::invalid($field, $path, 'a node must be an object');
        }
        $type = $node['type'] ?? null;
        if (!\is_string($type)) {
            throw InvalidRichTextException::invalid($field, $path, 'a node must have a string "type"');
        }
        if (!\in_array($type, self::NODE_TYPES, true)) {
            throw InvalidRichTextException::invalid($field, $path, \sprintf('node type "%s" is not allowed', $type));
        }

        $attrs = $this->attrs($node, $path, $field);

        switch ($type) {
            case 'text':
                if (!\is_string($node['text'] ?? null)) {
                    throw InvalidRichTextException::invalid($field, $path, 'a text node must have a string "text"');
                }
                break;
            case 'heading':
                $level = $attrs['level'] ?? null;
                if (!\is_int($level) || $level < 1 || $level > 6) {
                    throw InvalidRichTextException::invalid($field, $path, 'a heading must have an integer level from 1 to 6');
                }
                break;
            case 'image':
            case 'attachment':
                $attachmentId = $attrs['attachmentId'] ?? null;
                if (!\is_int($attachmentId) || $attachmentId < 1) {
                    throw InvalidRichTextException::invalid($field, $path, \sprintf('an %s node must have an integer "attachmentId"', $type));
                }
                $attachmentIds[] = $attachmentId;
                break;
        }

        $this->checkMarks($node, $path, $field);
        $this->checkContent($node, $path, $field, $attachmentIds);
    }

    /**
     * @param array<mixed> $node
     */
    private function checkMarks(array $node, string $path, string $field): void
    {
        if (!\array_key_exists('marks', $node)) {
            return;
        }
        $marks = $node['marks'];
        if (!\is_array($marks) || !array_is_list($marks)) {
            throw InvalidRichTextException::invalid($field, $path, '"marks" must be a list of marks');
        }
        foreach ($marks as $index => $mark) {
            $markPath = $path.'.marks['.$index.']';
            if (!\is_array($mark) || array_is_list($mark) || !\is_string($mark['type'] ?? null)) {
                throw InvalidRichTextException::invalid($field, $markPath, 'a mark must be an object with a string "type"');
            }
            if (!\in_array($mark['type'], self::MARK_TYPES, true)) {
                throw InvalidRichTextException::invalid($field, $markPath, \sprintf('mark type "%s" is not allowed', $mark['type']));
            }
            $attrs = $this->attrs($mark, $markPath, $field);
            if ('link' === $mark['type']) {
                $href = $attrs['href'] ?? null;
                if (!\is_string($href) || 1 !== preg_match(self::LINK_PATTERN, trim($href))) {
                    throw InvalidRichTextException::invalid($field, $markPath, 'a link must have an http, https or mailto "href"');
                }
            }
        }
    }

    /**
     * @param array<mixed> $item a node or a mark
     *
     * @return array<mixed> its attributes, [] when absent
     */
    private function attrs(array $item, string $path, string $field): array
    {
        if (!\array_key_exists('attrs', $item)) {
            return [];
        }
        if (!\is_array($item['attrs']) || ([] !== $item['attrs'] && array_is_list($item['attrs']))) {
            throw InvalidRichTextException::invalid($field, $path, '"attrs" must be an object');
        }

        return $item['attrs'];
    }

    /**
     * One query for all references of the document.
     *
     * @param list<int> $attachmentIds distinct
     */
    private function checkAttachments(array $attachmentIds, Task $task, AttachmentContext $context, ?Comment $comment, string $field): void
    {
        $taskId = $task->getId();
        $commentId = $comment?->getId();
        // A task (or comment) not yet persisted owns no attachment.
        if (null === $taskId || (AttachmentContext::Comment === $context && null === $commentId)) {
            throw InvalidRichTextException::foreignAttachments($field, $attachmentIds);
        }

        $query = $this->attachments->createQueryBuilder('attachment')
            ->select('attachment.id')
            ->where('attachment.id IN (:ids)')
            ->andWhere('IDENTITY(attachment.task) = :task')
            ->andWhere('attachment.context = :context')
            ->setParameter('ids', $attachmentIds)
            ->setParameter('task', $taskId)
            ->setParameter('context', $context->value);
        if (AttachmentContext::Comment === $context) {
            $query->andWhere('IDENTITY(attachment.comment) = :comment')->setParameter('comment', $commentId);
        }

        $found = array_map(intval(...), $query->getQuery()->getSingleColumnResult());
        $foreign = array_values(array_diff($attachmentIds, $found));
        if ([] !== $foreign) {
            throw InvalidRichTextException::foreignAttachments($field, $foreign);
        }
    }

    private static function fieldName(AttachmentContext $context): string
    {
        return match ($context) {
            AttachmentContext::Description => 'description',
            AttachmentContext::Dod => 'DoD',
            AttachmentContext::Comment => 'comment',
            AttachmentContext::Task => 'document',
        };
    }
}
