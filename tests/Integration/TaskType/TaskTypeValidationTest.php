<?php

namespace App\Tests\Integration\TaskType;

use App\Entity\TaskType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class TaskTypeValidationTest extends KernelTestCase
{
    private ValidatorInterface $validator;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->validator = self::getContainer()->get(ValidatorInterface::class);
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

    public function testValidTypeHasNoViolation(): void
    {
        $violations = $this->validator->validate(new TaskType('Bugfix'));

        self::assertCount(0, $violations, (string) $violations);
    }

    public function testBlankNameIsInvalid(): void
    {
        $violations = $this->validator->validate(new TaskType(''));

        self::assertContains('name', self::violatedProperties($violations));
    }

    public function testWhitespaceOnlyNameIsInvalid(): void
    {
        $violations = $this->validator->validate(new TaskType('   '));

        self::assertContains('name', self::violatedProperties($violations));
    }

    public function testNameLongerThan255CharactersIsInvalid(): void
    {
        $violations = $this->validator->validate(new TaskType(str_repeat('a', 256)));

        self::assertContains('name', self::violatedProperties($violations));
    }

    public function testNameOf255CharactersIsValid(): void
    {
        $violations = $this->validator->validate(new TaskType(str_repeat('a', 255)));

        self::assertCount(0, $violations, (string) $violations);
    }

    public function testRenamedTypeIsValidated(): void
    {
        $type = new TaskType('Bugfix');
        $type->rename('  ');

        self::assertContains('name', self::violatedProperties($this->validator->validate($type)));
    }
}
