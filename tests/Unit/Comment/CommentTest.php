<?php

namespace App\Tests\Unit\Comment;

use App\Entity\Comment;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use PHPUnit\Framework\TestCase;

final class CommentTest extends TestCase
{
    private Task $task;
    private Developer $author;

    protected function setUp(): void
    {
        $creator = new Developer('creator@example.com', 'Creator');
        $this->task = new Task('Fix the login page', new Project('Kanbai'), new Team('Core'), new TaskType('Bugfix'), $creator);
        $this->author = new Developer('author@example.com', 'Author');
    }

    /**
     * @return array<string, mixed>
     */
    private static function content(string $text): array
    {
        return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];
    }

    public function testConstructorSetsTaskAuthorAndContent(): void
    {
        $content = self::content('Looks good to me');

        $comment = new Comment($this->task, $this->author, $content);

        self::assertNull($comment->getId());
        self::assertSame($this->task, $comment->getTask());
        self::assertSame($this->author, $comment->getAuthor());
        self::assertSame($content, $comment->getContent());
    }

    public function testConstructorRequiresNonNullTaskAuthorAndContent(): void
    {
        $signature = [];
        foreach (new \ReflectionMethod(Comment::class, '__construct')->getParameters() as $parameter) {
            $type = $parameter->getType();
            self::assertInstanceOf(\ReflectionNamedType::class, $type);
            // TASK 053: the sprint occurrence (closing comment) is the only optional, nullable one.
            self::assertSame('sprintOccurrence' === $parameter->getName(), $type->allowsNull(), $parameter->getName());
            $signature[] = $type->getName();
        }

        self::assertSame([Task::class, Developer::class, 'array', SprintOccurrence::class], $signature);
    }

    public function testCreationDateIsSetInUtcAndUpdatedAtStartsEqual(): void
    {
        $before = new \DateTimeImmutable();
        $comment = new Comment($this->task, $this->author, self::content('Hello'));
        $after = new \DateTimeImmutable();

        self::assertSame('UTC', $comment->getCreatedAt()->getTimezone()->getName());
        self::assertGreaterThanOrEqual($before, $comment->getCreatedAt());
        self::assertLessThanOrEqual($after, $comment->getCreatedAt());
        self::assertEquals($comment->getCreatedAt(), $comment->getUpdatedAt());
    }

    public function testEditContentReplacesContentAndRefreshesUpdatedAtButNotCreatedAt(): void
    {
        $comment = new Comment($this->task, $this->author, self::content('First version'));
        $createdAt = $comment->getCreatedAt();

        usleep(1_000);
        $comment->editContent(self::content('Second version'));

        self::assertSame(self::content('Second version'), $comment->getContent());
        self::assertEquals($createdAt, $comment->getCreatedAt());
        self::assertGreaterThan($createdAt, $comment->getUpdatedAt());
        self::assertSame($this->author, $comment->getAuthor());
    }

    public function testTaskAndAuthorCannotBeChanged(): void
    {
        foreach (['setTask', 'setAuthor', 'setCreatedAt'] as $method) {
            self::assertFalse(method_exists(Comment::class, $method), sprintf('Comment must not expose %s().', $method));
        }
    }
}
