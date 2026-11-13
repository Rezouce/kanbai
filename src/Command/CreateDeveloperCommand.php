<?php

namespace App\Command;

use App\Domain\Developer\Exception\DuplicateEmailException;
use App\Dto\InvitationAcceptanceRequest;
use App\Service\Developer\DeveloperRegistration;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[AsCommand(name: 'app:developer:create', description: 'Creates a developer account (bootstraps the first account of a fresh install)')]
final class CreateDeveloperCommand extends Command
{
    public function __construct(
        private readonly DeveloperRegistration $registration,
        private readonly ValidatorInterface $validator,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('email', InputArgument::REQUIRED, 'Email address of the account')
            ->addArgument('name', InputArgument::REQUIRED, 'Display name')
            ->addOption('password-stdin', null, InputOption::VALUE_NONE, 'Read the password from standard input (the password is never accepted as an argument)');
    }

    public function __invoke(InputInterface $input, SymfonyStyle $io): int
    {
        $password = null;
        if ($input->getOption('password-stdin')) {
            $password = $this->readFromStream($input);
        } elseif ($input->isInteractive()) {
            $question = new Question('Password (at least 12 characters)');
            $question->setHidden(true);
            $question->setHiddenFallback(false);
            $answer = $io->askQuestion($question);
            $password = \is_string($answer) ? $answer : null;
        } else {
            $io->error('No password source: use --password-stdin to read the password from standard input (it is never accepted as an argument).');

            return Command::FAILURE;
        }

        if (null === $password || '' === $password) {
            $io->error('The password is empty.');

            return Command::FAILURE;
        }

        $violations = $this->validator->validatePropertyValue(InvitationAcceptanceRequest::class, 'password', $password);
        if (\count($violations) > 0) {
            foreach ($violations as $violation) {
                $io->error('password: '.$violation->getMessage());
            }

            return Command::FAILURE;
        }

        try {
            $developer = $this->registration->register((string) $input->getArgument('email'), (string) $input->getArgument('name'), $password);
        } catch (DuplicateEmailException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        } catch (ValidationFailedException $e) {
            $io->error($this->formatViolations($e->getViolations()));

            return Command::FAILURE;
        }

        $io->success(\sprintf('Developer account created for %s.', $developer->getEmail()));

        return Command::SUCCESS;
    }

    private function readFromStream(InputInterface $input): ?string
    {
        $stream = $input instanceof StreamableInputInterface ? $input->getStream() : null;
        $line = stream_get_contents($stream ?? \STDIN);

        return false === $line ? null : preg_replace('/\r?\n\z/', '', $line);
    }

    private function formatViolations(ConstraintViolationListInterface $violations): string
    {
        $lines = [];
        foreach ($violations as $violation) {
            $lines[] = \sprintf('%s: %s', $violation->getPropertyPath(), $violation->getMessage());
        }

        return implode("\n", $lines);
    }
}
