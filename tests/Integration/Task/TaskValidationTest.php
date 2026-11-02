<?php

namespace App\Tests\Integration\Task;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class TaskValidationTest extends KernelTestCase
{
    private ValidatorInterface $validator;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->validator = self::getContainer()->get(ValidatorInterface::class);
    }

    private static function newTask(string $title): Task
    {
        return new Task(
            $title,
            new Project('Kanbai'),
            new Team('Core'),
            new TaskType('Bugfix'),
            new Developer('creator@example.com', 'Creator'),
        );
    }

    /**
     * @return list<string>
     */
    private static function violatedProperties(ConstraintViolationListInterface $violations): array
    {
        $paths = [];
        foreach ($violations as $violation) {
            $paths[] = $violation->getPropertyPath();
        }

        return $paths;
    }

    public function testValidMinimalTaskHasNoViolation(): void
    {
        $violations = $this->validator->validate(self::newTask('Fix the login page'));

        self::assertCount(0, $violations, (string) $violations);
    }

    public function testValidTaskWithAllOptionalFieldsHasNoViolation(): void
    {
        $task = self::newTask('Fix the login page');
        $task->setDescription(['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Context']]],
        ]]);
        $task->setDod(['type' => 'doc', 'content' => []]);
        $task->setStoryPoints(2.5);
        $task->assign(new Developer('alice@example.com', 'Alice'));

        $violations = $this->validator->validate($task);

        self::assertCount(0, $violations, (string) $violations);
    }

    public function testBlankTitleIsInvalid(): void
    {
        $violations = $this->validator->validate(self::newTask(''));

        self::assertContains('title', self::violatedProperties($violations));
    }

    public function testWhitespaceOnlyTitleIsInvalid(): void
    {
        $violations = $this->validator->validate(self::newTask("  \t "));

        self::assertContains('title', self::violatedProperties($violations));
    }

    public function testChangingTheTitleToBlankIsInvalid(): void
    {
        $task = self::newTask('Fix the login page');
        $task->setTitle('   ');

        self::assertContains('title', self::violatedProperties($this->validator->validate($task)));
    }

    public function testTitleLongerThan255CharactersIsInvalid(): void
    {
        self::assertCount(0, $this->validator->validate(self::newTask(str_repeat('a', 255))));

        $violations = $this->validator->validate(self::newTask(str_repeat('a', 256)));

        self::assertContains('title', self::violatedProperties($violations));
    }
}
