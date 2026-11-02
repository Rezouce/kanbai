<?php

namespace App\Tests\Integration\Developer;

use App\Entity\Developer;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class DeveloperValidationTest extends KernelTestCase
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

    public function testValidDeveloperHasNoViolation(): void
    {
        $violations = $this->validator->validate(new Developer('alice@example.com', 'Alice'));

        self::assertCount(0, $violations, (string) $violations);
    }

    public function testBlankEmailIsInvalid(): void
    {
        $violations = $this->validator->validate(new Developer('', 'Alice'));

        self::assertContains('email', self::violatedProperties($violations));
    }

    public function testMalformedEmailIsInvalid(): void
    {
        $violations = $this->validator->validate(new Developer('not-an-email', 'Alice'));

        self::assertContains('email', self::violatedProperties($violations));
    }

    public function testBlankNameIsInvalid(): void
    {
        $violations = $this->validator->validate(new Developer('alice@example.com', ''));

        self::assertContains('name', self::violatedProperties($violations));
    }

    public function testWhitespaceOnlyNameIsInvalid(): void
    {
        $violations = $this->validator->validate(new Developer('alice@example.com', '   '));

        self::assertContains('name', self::violatedProperties($violations));
    }
}
