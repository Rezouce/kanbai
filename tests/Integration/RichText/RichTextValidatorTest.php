<?php

namespace App\Tests\Integration\RichText;

use App\Domain\Attachment\AttachmentContext;
use App\Domain\RichText\Exception\InvalidRichTextException;
use App\Entity\Attachment;
use App\Entity\Comment;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Service\RichText\RichTextValidator;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 027: validation of rich text documents (TipTap/ProseMirror JSON).
 *
 * Contract:
 * - App\Service\RichText\RichTextValidator::validate(?array $document, Task $task,
 *   AttachmentContext $context, ?Comment $comment = null): void
 *   throws App\Domain\RichText\Exception\InvalidRichTextException (a \DomainException) when the
 *   document is invalid; returns silently otherwise. Reused for comments (TASK 030).
 * - null = empty document, valid.
 * - Root: {"type": "doc", "content": [...]}. Every node is an object with a string "type";
 *   "content", when present, is a list of nodes; "marks", when present, is a list of marks.
 * - Allowed node types: doc (root only), paragraph, heading (attrs.level integer 1..6), text
 *   (string "text", optional marks), bulletList, orderedList, listItem, blockquote, codeBlock,
 *   hardBreak, horizontalRule, image, attachment. Anything else is refused (no raw HTML).
 * - Allowed marks: bold, italic, underline, strike, code, link (attrs.href: http, https or
 *   mailto URL only). Anything else is refused.
 * - Extra attributes produced by TipTap (orderedList.start, codeBlock.language, link
 *   target/rel/class, image alt/title...) are accepted.
 * - image / attachment: integer attrs.attachmentId referencing an Attachment of the SAME task
 *   and the SAME context ($context); for AttachmentContext::Comment, also of the same $comment.
 *
 * Fetched with static::getContainer()->get(...): the service must stay available in the test
 * container (used by another service, or a public `test.` alias).
 */
final class RichTextValidatorTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private RichTextValidator $validator;
    private string $suffix;
    private Developer $developer;
    private Task $task;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->validator = self::getContainer()->get(RichTextValidator::class);
        $this->suffix = bin2hex(random_bytes(4));
        $this->developer = $this->newDeveloper('richtext-'.$this->suffix.'@example.com', 'Alice');
        $this->task = $this->newTask('Fix login');
    }

    public function testInvalidRichTextExceptionIsADomainException(): void
    {
        self::assertTrue(is_subclass_of(InvalidRichTextException::class, \DomainException::class));
    }

    public function testNullIsAValidEmptyDocument(): void
    {
        $this->validator->validate(null, $this->task, AttachmentContext::Description);

        $this->addToAssertionCount(1);
    }

    public function testAcceptsEveryAllowedNodeAndMark(): void
    {
        $document = ['type' => 'doc', 'content' => [
            ['type' => 'heading', 'attrs' => ['level' => 1], 'content' => [['type' => 'text', 'text' => 'Title']]],
            ['type' => 'heading', 'attrs' => ['level' => 6], 'content' => [['type' => 'text', 'text' => 'Small title']]],
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => 'plain '],
                ['type' => 'text', 'text' => 'bold', 'marks' => [['type' => 'bold']]],
                ['type' => 'text', 'text' => 'italic', 'marks' => [['type' => 'italic']]],
                ['type' => 'text', 'text' => 'underline', 'marks' => [['type' => 'underline']]],
                ['type' => 'text', 'text' => 'strike', 'marks' => [['type' => 'strike']]],
                ['type' => 'text', 'text' => 'code', 'marks' => [['type' => 'code']]],
                ['type' => 'hardBreak'],
                ['type' => 'text', 'text' => 'both', 'marks' => [['type' => 'bold'], ['type' => 'italic']]],
                ['type' => 'text', 'text' => 'site', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'https://example.com/a?b=c', 'target' => '_blank', 'rel' => 'noopener noreferrer nofollow', 'class' => null]]]],
                ['type' => 'text', 'text' => 'old site', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'http://example.com']]]],
                ['type' => 'text', 'text' => 'mail', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'mailto:alice@example.com']]]],
            ]],
            ['type' => 'paragraph'],
            ['type' => 'bulletList', 'content' => [
                ['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'one']]]]],
            ]],
            ['type' => 'orderedList', 'attrs' => ['start' => 1], 'content' => [
                ['type' => 'listItem', 'content' => [
                    ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'two']]],
                    ['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'nested']]]]]]],
                ]],
            ]],
            ['type' => 'blockquote', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'quote']]]]],
            ['type' => 'codeBlock', 'attrs' => ['language' => null], 'content' => [['type' => 'text', 'text' => 'php bin/phpunit']]],
            ['type' => 'horizontalRule'],
        ]];

        $this->validator->validate($document, $this->task, AttachmentContext::Description);

        $this->addToAssertionCount(1);
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function invalidDocuments(): iterable
    {
        $paragraph = static fn (array $inline): array => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => $inline]]];
        $linked = static fn (mixed $attrs): array => $paragraph([['type' => 'text', 'text' => 'click', 'marks' => [['type' => 'link', 'attrs' => $attrs]]]]);

        yield 'empty array' => [[]];
        yield 'root is not a doc' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'x']]]];
        yield 'root without type' => [['content' => []]];
        yield 'content is not a list' => [['type' => 'doc', 'content' => 'hello']];
        yield 'raw html string as a node' => [['type' => 'doc', 'content' => ['<p>hello</p>']]];
        yield 'node without type' => [['type' => 'doc', 'content' => [['content' => [['type' => 'text', 'text' => 'x']]]]]];
        yield 'node type is not a string' => [['type' => 'doc', 'content' => [['type' => 42]]]];
        yield 'unknown node type' => [['type' => 'doc', 'content' => [['type' => 'iframe', 'attrs' => ['src' => 'https://evil.example']]]]];
        yield 'html node' => [['type' => 'doc', 'content' => [['type' => 'html', 'text' => '<script>alert(1)</script>']]]];
        yield 'nested doc' => [['type' => 'doc', 'content' => [['type' => 'doc', 'content' => []]]]];
        yield 'unknown node deep in a list' => [['type' => 'doc', 'content' => [
            ['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [['type' => 'script', 'content' => [['type' => 'text', 'text' => 'alert(1)']]]]]]],
        ]]];
        yield 'paragraph content is not a list' => [['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => 'hello']]]];
        yield 'text without text' => [$paragraph([['type' => 'text']])];
        yield 'text is not a string' => [$paragraph([['type' => 'text', 'text' => 42]])];
        yield 'unknown mark' => [$paragraph([['type' => 'text', 'text' => 'x', 'marks' => [['type' => 'highlight']]]])];
        yield 'marks is not a list' => [$paragraph([['type' => 'text', 'text' => 'x', 'marks' => 'bold']])];
        yield 'mark without type' => [$paragraph([['type' => 'text', 'text' => 'x', 'marks' => [['attrs' => []]]]])];
        yield 'link without href' => [$linked(['target' => '_blank'])];
        yield 'link without attrs' => [$paragraph([['type' => 'text', 'text' => 'x', 'marks' => [['type' => 'link']]]])];
        yield 'javascript link' => [$linked(['href' => 'javascript:alert(1)'])];
        yield 'obfuscated javascript link' => [$linked(['href' => ' JavaScript:alert(1)'])];
        yield 'data link' => [$linked(['href' => 'data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg=='])];
        yield 'relative link' => [$linked(['href' => '/api/tasks'])];
        yield 'href is not a string' => [$linked(['href' => 42])];
        yield 'heading level 0' => [['type' => 'doc', 'content' => [['type' => 'heading', 'attrs' => ['level' => 0], 'content' => [['type' => 'text', 'text' => 'x']]]]]];
        yield 'heading level 7' => [['type' => 'doc', 'content' => [['type' => 'heading', 'attrs' => ['level' => 7], 'content' => [['type' => 'text', 'text' => 'x']]]]]];
        yield 'heading level as a string' => [['type' => 'doc', 'content' => [['type' => 'heading', 'attrs' => ['level' => '2'], 'content' => [['type' => 'text', 'text' => 'x']]]]]];
        yield 'heading without level' => [['type' => 'doc', 'content' => [['type' => 'heading', 'content' => [['type' => 'text', 'text' => 'x']]]]]];
        yield 'image without attrs' => [['type' => 'doc', 'content' => [['type' => 'image']]]];
        yield 'image without attachment id' => [['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['src' => 'https://example.com/a.png']]]]];
        yield 'image attachment id as a string' => [['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['attachmentId' => '1']]]]];
        yield 'image of an unknown attachment' => [['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['attachmentId' => 2147483647]]]]];
        yield 'attachment without attachment id' => [['type' => 'doc', 'content' => [['type' => 'attachment', 'attrs' => ['name' => 'logs.zip']]]]];
        yield 'attachment of an unknown attachment' => [['type' => 'doc', 'content' => [['type' => 'attachment', 'attrs' => ['attachmentId' => 2147483647, 'name' => 'logs.zip']]]]];
    }

    /**
     * @param array<mixed> $document
     */
    #[DataProvider('invalidDocuments')]
    public function testRefusesInvalidDocuments(array $document): void
    {
        $this->expectException(InvalidRichTextException::class);

        $this->validator->validate($document, $this->task, AttachmentContext::Description);
    }

    // ---------------------------------------------------------------- attachments

    public function testAcceptsAnImageAndAnAttachmentOfTheTaskDescription(): void
    {
        $image = $this->persist(Attachment::forDescription($this->task, $this->developer, 'screen.png', 'image/png', 10, $this->key()));
        $file = $this->persist(Attachment::forDescription($this->task, $this->developer, 'logs.zip', 'application/zip', 10, $this->key()));

        $this->validator->validate($this->documentWith([
            ['type' => 'image', 'attrs' => ['attachmentId' => $image->getId()]],
            ['type' => 'image', 'attrs' => ['attachmentId' => $image->getId(), 'alt' => 'Screenshot', 'title' => null]],
            ['type' => 'attachment', 'attrs' => ['attachmentId' => $file->getId(), 'name' => 'logs.zip']],
        ]), $this->task, AttachmentContext::Description);

        $this->addToAssertionCount(1);
    }

    public function testAcceptsAnImageOfTheTaskDod(): void
    {
        $image = $this->persist(Attachment::forDod($this->task, $this->developer, 'screen.png', 'image/png', 10, $this->key()));

        $this->validator->validate($this->imageDocument($image), $this->task, AttachmentContext::Dod);

        $this->addToAssertionCount(1);
    }

    public function testRefusesAnImageOfAnotherTask(): void
    {
        $otherTask = $this->newTask('Other task');
        $image = $this->persist(Attachment::forDescription($otherTask, $this->developer, 'screen.png', 'image/png', 10, $this->key()));

        $this->expectException(InvalidRichTextException::class);

        $this->validator->validate($this->imageDocument($image), $this->task, AttachmentContext::Description);
    }

    public function testRefusesAnAttachmentNodeOfAnotherTask(): void
    {
        $otherTask = $this->newTask('Other task');
        $file = $this->persist(Attachment::forDescription($otherTask, $this->developer, 'logs.zip', 'application/zip', 10, $this->key()));

        $this->expectException(InvalidRichTextException::class);

        $this->validator->validate($this->documentWith([
            ['type' => 'attachment', 'attrs' => ['attachmentId' => $file->getId(), 'name' => 'logs.zip']],
        ]), $this->task, AttachmentContext::Description);
    }

    public function testRefusesADodImageInTheDescription(): void
    {
        $image = $this->persist(Attachment::forDod($this->task, $this->developer, 'screen.png', 'image/png', 10, $this->key()));

        $this->expectException(InvalidRichTextException::class);

        $this->validator->validate($this->imageDocument($image), $this->task, AttachmentContext::Description);
    }

    public function testRefusesADescriptionImageInTheDod(): void
    {
        $image = $this->persist(Attachment::forDescription($this->task, $this->developer, 'screen.png', 'image/png', 10, $this->key()));

        $this->expectException(InvalidRichTextException::class);

        $this->validator->validate($this->imageDocument($image), $this->task, AttachmentContext::Dod);
    }

    public function testRefusesADirectTaskAttachmentInTheDescription(): void
    {
        $file = $this->persist(Attachment::forTask($this->task, $this->developer, 'screen.png', 'image/png', 10, $this->key()));

        $this->expectException(InvalidRichTextException::class);

        $this->validator->validate($this->imageDocument($file), $this->task, AttachmentContext::Description);
    }

    public function testRefusesAnInvalidNodeNextToAValidImage(): void
    {
        $image = $this->persist(Attachment::forDescription($this->task, $this->developer, 'screen.png', 'image/png', 10, $this->key()));

        $this->expectException(InvalidRichTextException::class);

        $this->validator->validate($this->documentWith([
            ['type' => 'image', 'attrs' => ['attachmentId' => $image->getId()]],
            ['type' => 'video', 'attrs' => ['src' => 'https://example.com/a.mp4']],
        ]), $this->task, AttachmentContext::Description);
    }

    // ---------------------------------------------------------------- comments (TASK 030)

    public function testAcceptsAnImageOfTheSameComment(): void
    {
        $comment = $this->newComment($this->task);
        $image = $this->persist(Attachment::forComment($comment, $this->developer, 'screen.png', 'image/png', 10, $this->key()));

        $this->validator->validate($this->imageDocument($image), $this->task, AttachmentContext::Comment, $comment);

        $this->addToAssertionCount(1);
    }

    public function testRefusesAnImageOfAnotherCommentOfTheSameTask(): void
    {
        $comment = $this->newComment($this->task);
        $otherComment = $this->newComment($this->task);
        $image = $this->persist(Attachment::forComment($otherComment, $this->developer, 'screen.png', 'image/png', 10, $this->key()));

        $this->expectException(InvalidRichTextException::class);

        $this->validator->validate($this->imageDocument($image), $this->task, AttachmentContext::Comment, $comment);
    }

    public function testRefusesADescriptionImageInAComment(): void
    {
        $comment = $this->newComment($this->task);
        $image = $this->persist(Attachment::forDescription($this->task, $this->developer, 'screen.png', 'image/png', 10, $this->key()));

        $this->expectException(InvalidRichTextException::class);

        $this->validator->validate($this->imageDocument($image), $this->task, AttachmentContext::Comment, $comment);
    }

    public function testRefusesACommentImageInTheDescription(): void
    {
        $comment = $this->newComment($this->task);
        $image = $this->persist(Attachment::forComment($comment, $this->developer, 'screen.png', 'image/png', 10, $this->key()));

        $this->expectException(InvalidRichTextException::class);

        $this->validator->validate($this->imageDocument($image), $this->task, AttachmentContext::Description);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param list<array<string, mixed>> $blocks
     *
     * @return array<string, mixed>
     */
    private function documentWith(array $blocks): array
    {
        return ['type' => 'doc', 'content' => array_merge(
            [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'See below:']]]],
            $blocks,
        )];
    }

    /**
     * @return array<string, mixed>
     */
    private function imageDocument(Attachment $attachment): array
    {
        return $this->documentWith([['type' => 'image', 'attrs' => ['attachmentId' => $attachment->getId()]]]);
    }

    private function newDeveloper(string $email, string $name): Developer
    {
        $developer = new Developer($email, $name);
        $developer->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $this->entityManager->persist($developer);
        $this->entityManager->flush();

        return $developer;
    }

    private function newTask(string $title): Task
    {
        $unique = $title.' '.bin2hex(random_bytes(4));
        $project = new Project('Project '.$unique);
        $team = new Team('Team '.$unique);
        $type = new TaskType('Type '.$unique);
        $this->entityManager->persist($project);
        $this->entityManager->persist($team);
        $this->entityManager->persist($type);
        $task = new Task($title, $project, $team, $type, $this->developer);
        $this->entityManager->persist($task);
        $this->entityManager->flush();

        return $task;
    }

    private function newComment(Task $task): Comment
    {
        $comment = new Comment($task, $this->developer, ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'A comment']]]]]);
        $this->entityManager->persist($comment);
        $this->entityManager->flush();

        return $comment;
    }

    private function persist(Attachment $attachment): Attachment
    {
        $this->entityManager->persist($attachment);
        $this->entityManager->flush();

        return $attachment;
    }

    private function key(): string
    {
        return 'richtext-'.bin2hex(random_bytes(12));
    }
}
