<?php

namespace App\Tests\Integration\Team;

use App\Entity\Team;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class TeamValidationTest extends KernelTestCase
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

    public function testValidTeamHasNoViolation(): void
    {
        $violations = $this->validator->validate(new Team('Backend'));

        self::assertCount(0, $violations, (string) $violations);
    }

    public function testBlankNameIsInvalid(): void
    {
        $violations = $this->validator->validate(new Team(''));

        self::assertContains('name', self::violatedProperties($violations));
    }

    public function testWhitespaceOnlyNameIsInvalid(): void
    {
        $violations = $this->validator->validate(new Team('   '));

        self::assertContains('name', self::violatedProperties($violations));
    }

    public function testNameLongerThan255CharactersIsInvalid(): void
    {
        $violations = $this->validator->validate(new Team(str_repeat('a', 256)));

        self::assertContains('name', self::violatedProperties($violations));
    }

    public function testNameOf255CharactersIsValid(): void
    {
        $violations = $this->validator->validate(new Team(str_repeat('a', 255)));

        self::assertCount(0, $violations, (string) $violations);
    }
}
