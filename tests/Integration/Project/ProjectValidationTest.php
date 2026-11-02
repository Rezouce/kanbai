<?php

namespace App\Tests\Integration\Project;

use App\Entity\Project;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class ProjectValidationTest extends KernelTestCase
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

    public function testValidProjectWithoutUrlHasNoViolation(): void
    {
        $violations = $this->validator->validate(new Project('Kanbai'));

        self::assertCount(0, $violations, (string) $violations);
    }

    public function testValidProjectWithUrlHasNoViolation(): void
    {
        $violations = $this->validator->validate(new Project('Kanbai', 'https://kanbai.example.com/board?x=1'));

        self::assertCount(0, $violations, (string) $violations);
    }

    public function testHttpUrlIsValid(): void
    {
        $violations = $this->validator->validate(new Project('Kanbai', 'http://kanbai.example.com'));

        self::assertCount(0, $violations, (string) $violations);
    }

    public function testEmptyUrlIsValidBecauseItMeansNoUrl(): void
    {
        $violations = $this->validator->validate(new Project('Kanbai', ''));

        self::assertCount(0, $violations, (string) $violations);
    }

    public function testBlankNameIsInvalid(): void
    {
        $violations = $this->validator->validate(new Project(''));

        self::assertContains('name', self::violatedProperties($violations));
    }

    public function testWhitespaceOnlyNameIsInvalid(): void
    {
        $violations = $this->validator->validate(new Project('   '));

        self::assertContains('name', self::violatedProperties($violations));
    }

    public function testRenamingToBlankIsInvalid(): void
    {
        $project = new Project('Kanbai');
        $project->rename('  ');

        self::assertContains('name', self::violatedProperties($this->validator->validate($project)));
    }

    public function testNameLongerThan255CharactersIsInvalid(): void
    {
        self::assertCount(0, $this->validator->validate(new Project(str_repeat('a', 255))));

        $violations = $this->validator->validate(new Project(str_repeat('a', 256)));

        self::assertContains('name', self::violatedProperties($violations));
    }

    public function testMalformedUrlIsInvalid(): void
    {
        $violations = $this->validator->validate(new Project('Kanbai', 'not a url'));

        self::assertContains('url', self::violatedProperties($violations));
    }

    public function testUrlWithoutHttpSchemeIsInvalid(): void
    {
        $violations = $this->validator->validate(new Project('Kanbai', 'kanbai.example.com'));

        self::assertContains('url', self::violatedProperties($violations));
    }

    public function testNonHttpUrlIsInvalid(): void
    {
        $violations = $this->validator->validate(new Project('Kanbai', 'javascript:alert(1)'));

        self::assertContains('url', self::violatedProperties($violations));
    }

    public function testSettingAMalformedUrlIsInvalid(): void
    {
        $project = new Project('Kanbai', 'https://kanbai.example.com');
        $project->setUrl('htp:/broken');

        self::assertContains('url', self::violatedProperties($this->validator->validate($project)));
    }
}
