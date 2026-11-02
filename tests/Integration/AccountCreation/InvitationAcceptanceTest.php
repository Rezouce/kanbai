<?php

namespace App\Tests\Integration\AccountCreation;

use App\Domain\Developer\Exception\DuplicateEmailException;
use App\Domain\Invitation\Exception\InvitationNotFoundException;
use App\Entity\Developer;
use App\Entity\Invitation;
use App\Repository\DeveloperRepository;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Developer\McpTokenManager;
use App\Service\Invitation\InvitationAcceptance;
use App\Service\Invitation\InvitationResolver;
use App\Service\Invitation\InvitationSender;
use App\Service\Invitation\IssuedInvitation;
use App\Tests\Integration\Attachment\TestStorageDirectoryTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * TASK 014: account creation from an invitation, service level.
 *
 * Contract: App\Service\Invitation\InvitationAcceptance::accept(
 *     string $token, string $name, string $plainPassword, ?\SplFileInfo $avatar = null,
 * ): Developer
 *
 * - creates an active developer whose email is the invitation's email, with a hashed
 *   password and an auto-generated MCP token, and marks the invitation consumed,
 *   atomically (on any failure the invitation stays pending and nothing is created);
 * - the avatar file, when given, is copied into the storage directory
 *   (parameter "kanbai.storage_dir") and the developer's avatar reference is set;
 * - unknown, invalidated (re-invited) or consumed token:
 *   App\Domain\Invitation\Exception\InvitationNotFoundException (a \DomainException);
 * - blank name or blank password: Symfony ValidationFailedException;
 * - email already used by an account: App\Domain\Developer\Exception\DuplicateEmailException.
 */
final class InvitationAcceptanceTest extends KernelTestCase
{
    use TestStorageDirectoryTrait;

    private const string PASSWORD = 'S3cret-password!';

    /** Smallest valid PNG (1x1 transparent pixel). */
    private const string PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\x9cc\x00\x01\x00\x00\x05\x00\x01\r\n-\xb4\x00\x00\x00\x00IEND\xaeB`\x82";

    private EntityManagerInterface $entityManager;
    private InvitationAcceptance $acceptance;
    private Developer $inviter;
    private ?string $temporaryFile = null;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->acceptance = $container->get(InvitationAcceptance::class);

        /** @var DeveloperRegistration $registration */
        $registration = $container->get(DeveloperRegistration::class);
        $this->inviter = $registration->register('inviter@example.com', 'Inviter', self::PASSWORD);
    }

    protected function tearDown(): void
    {
        if (null !== $this->temporaryFile && is_file($this->temporaryFile)) {
            unlink($this->temporaryFile);
        }
        self::wipeStorageDirectory();
        parent::tearDown();
    }

    public function testAcceptCreatesAnActiveDeveloperWithTheInvitationEmail(): void
    {
        $issued = $this->invite('newcomer@example.com');

        $developer = $this->acceptance->accept($issued->token, 'Newcomer', self::PASSWORD);

        self::assertIsInt($developer->getId());
        self::assertSame('newcomer@example.com', $developer->getEmail());
        self::assertSame('Newcomer', $developer->getName());
        self::assertTrue($developer->isActive());
        self::assertNull($developer->getAvatar());

        $this->entityManager->clear();
        $reloaded = $this->developers()->findOneByEmail('newcomer@example.com');
        self::assertNotNull($reloaded);
        self::assertSame($developer->getId(), $reloaded->getId());
        self::assertSame('Newcomer', $reloaded->getName());
        self::assertTrue($reloaded->isActive());
    }

    public function testPasswordIsStoredHashed(): void
    {
        $issued = $this->invite('newcomer@example.com');

        $developer = $this->acceptance->accept($issued->token, 'Newcomer', self::PASSWORD);

        $hash = (string) $developer->getPassword();
        self::assertNotSame(self::PASSWORD, $hash);
        self::assertStringNotContainsString(self::PASSWORD, $hash);
        self::assertTrue(password_verify(self::PASSWORD, $hash));
    }

    public function testMcpTokenIsGeneratedAutomatically(): void
    {
        $issued = $this->invite('newcomer@example.com');

        $developer = $this->acceptance->accept($issued->token, 'Newcomer', self::PASSWORD);

        self::assertNotNull($developer->getMcpTokenHash());
        self::assertNotNull($developer->getMcpTokenEncrypted());

        /** @var McpTokenManager $tokens */
        $tokens = self::getContainer()->get(McpTokenManager::class);
        $token = $tokens->reveal($developer);
        self::assertNotSame('', $token);
        self::assertSame($developer->getId(), $tokens->findActiveDeveloperByToken($token)?->getId());
    }

    public function testInvitationIsMarkedConsumed(): void
    {
        $issued = $this->invite('newcomer@example.com');

        $this->acceptance->accept($issued->token, 'Newcomer', self::PASSWORD);

        $invitation = $this->reload($issued->invitation);
        self::assertNotNull($invitation->getConsumedAt());
        self::assertFalse($invitation->isPending());
        self::assertNull($this->resolver()->findPendingByToken($issued->token));
    }

    public function testConsumedTokenCannotBeReused(): void
    {
        $issued = $this->invite('newcomer@example.com');
        $this->acceptance->accept($issued->token, 'Newcomer', self::PASSWORD);

        try {
            $this->acceptance->accept($issued->token, 'Someone else', 'An0ther-password!');
            self::fail('A consumed invitation must not be accepted twice.');
        } catch (InvitationNotFoundException $e) {
            self::assertInstanceOf(\DomainException::class, $e);
        }

        $this->entityManager->clear();
        self::assertSame('Newcomer', $this->developers()->findOneByEmail('newcomer@example.com')?->getName());
    }

    public function testUnknownTokenIsRejected(): void
    {
        $this->expectException(InvitationNotFoundException::class);

        $this->acceptance->accept('this-token-does-not-exist', 'Newcomer', self::PASSWORD);
    }

    public function testInvalidatedTokenIsRejectedButTheNewOneWorks(): void
    {
        $first = $this->invite('newcomer@example.com');
        $second = $this->invite('newcomer@example.com');

        try {
            $this->acceptance->accept($first->token, 'Newcomer', self::PASSWORD);
            self::fail('An invalidated invitation must not be accepted.');
        } catch (InvitationNotFoundException) {
        }
        self::assertNull($this->developers()->findOneByEmail('newcomer@example.com'));

        $developer = $this->acceptance->accept($second->token, 'Newcomer', self::PASSWORD);
        self::assertSame('newcomer@example.com', $developer->getEmail());
    }

    public function testBlankNameIsRejectedAndNothingChanges(): void
    {
        $issued = $this->invite('newcomer@example.com');

        try {
            $this->acceptance->accept($issued->token, '   ', self::PASSWORD);
            self::fail('A blank name must be rejected.');
        } catch (ValidationFailedException) {
        }

        $this->assertNothingWasCreated($issued);
    }

    public function testBlankPasswordIsRejectedAndNothingChanges(): void
    {
        $issued = $this->invite('newcomer@example.com');

        try {
            $this->acceptance->accept($issued->token, 'Newcomer', '');
            self::fail('A blank password must be rejected.');
        } catch (ValidationFailedException) {
        }

        $this->assertNothingWasCreated($issued);
    }

    public function testFailedCreationLeavesNoAvatarFileBehind(): void
    {
        $issued = $this->invite('newcomer@example.com');

        try {
            $this->acceptance->accept($issued->token, '', self::PASSWORD, $this->pngFile());
            self::fail('A blank name must be rejected.');
        } catch (ValidationFailedException) {
        }

        $this->assertNothingWasCreated($issued);
        self::assertSame([], $this->storedFilesWithContent(self::PNG));
    }

    public function testEmailAlreadyUsedByAnAccountIsRejectedAndInvitationStaysPending(): void
    {
        $issued = $this->invite('newcomer@example.com');
        // An account created meanwhile with the invited email (e.g. through another invitation flow).
        /** @var DeveloperRegistration $registration */
        $registration = self::getContainer()->get(DeveloperRegistration::class);
        $existing = $registration->register('newcomer@example.com', 'Already there', self::PASSWORD);

        try {
            $this->acceptance->accept($issued->token, 'Newcomer', 'An0ther-password!');
            self::fail('The invited email is already used by an account.');
        } catch (DuplicateEmailException) {
        }

        $this->entityManager->clear();
        $invitation = $this->entityManager->find(Invitation::class, $issued->invitation->getId());
        self::assertNotNull($invitation);
        self::assertTrue($invitation->isPending());
        self::assertNull($invitation->getConsumedAt());
        self::assertSame($existing->getId(), $this->developers()->findOneByEmail('newcomer@example.com')?->getId());
        self::assertSame('Already there', $this->developers()->findOneByEmail('newcomer@example.com')?->getName());
    }

    public function testAvatarIsStoredInTheStorageDirectoryAndReferenced(): void
    {
        $issued = $this->invite('newcomer@example.com');

        $developer = $this->acceptance->accept($issued->token, 'Newcomer', self::PASSWORD, $this->pngFile());

        self::assertNotNull($developer->getAvatar());
        self::assertNotSame('', $developer->getAvatar());

        $stored = $this->storedFilesWithContent(self::PNG);
        self::assertCount(1, $stored, 'The avatar must be copied once into the storage directory.');
        self::assertPathIsInsideStorage($stored[0]);

        $this->entityManager->clear();
        self::assertSame(
            $developer->getAvatar(),
            $this->developers()->findOneByEmail('newcomer@example.com')?->getAvatar(),
        );
    }

    private function invite(string $email): IssuedInvitation
    {
        /** @var InvitationSender $sender */
        $sender = self::getContainer()->get(InvitationSender::class);

        return $sender->invite($this->inviter, $email);
    }

    private function resolver(): InvitationResolver
    {
        return self::getContainer()->get(InvitationResolver::class);
    }

    private function developers(): DeveloperRepository
    {
        return $this->entityManager->getRepository(Developer::class);
    }

    private function reload(Invitation $invitation): Invitation
    {
        $id = $invitation->getId();
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Invitation::class, $id);
        self::assertNotNull($reloaded);

        return $reloaded;
    }

    private function assertNothingWasCreated(IssuedInvitation $issued): void
    {
        $invitation = $this->reload($issued->invitation);
        self::assertTrue($invitation->isPending());
        self::assertNull($invitation->getConsumedAt());
        self::assertSame($invitation->getId(), $this->resolver()->findPendingByToken($issued->token)?->getId());
        self::assertNull($this->developers()->findOneByEmail('newcomer@example.com'));
    }

    private function pngFile(): \SplFileInfo
    {
        $this->temporaryFile = tempnam(sys_get_temp_dir(), 'kanbai-avatar-');
        self::assertNotFalse($this->temporaryFile);
        file_put_contents($this->temporaryFile, self::PNG);

        return new \SplFileInfo($this->temporaryFile);
    }

    /**
     * @return list<string> paths of the files of the storage directory having exactly this content
     */
    private function storedFilesWithContent(string $content): array
    {
        $directory = self::storageDirectory();
        if (!is_dir($directory)) {
            return [];
        }

        $matches = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->isFile() && file_get_contents($file->getPathname()) === $content) {
                $matches[] = $file->getPathname();
            }
        }

        return $matches;
    }
}
