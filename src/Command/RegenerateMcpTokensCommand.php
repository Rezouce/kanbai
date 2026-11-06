<?php

namespace App\Command;

use App\Repository\DeveloperRepository;
use App\Service\Developer\McpTokenManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:mcp-tokens:regenerate', description: 'Regenerates the MCP token of every developer (required after rotating MCP_TOKEN_ENCRYPTION_KEY)')]
final class RegenerateMcpTokensCommand extends Command
{
    public function __construct(
        private readonly DeveloperRepository $developers,
        private readonly McpTokenManager $tokens,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $count = 0;
        foreach ($this->developers->findAll() as $developer) {
            $this->tokens->assignNewToken($developer);
            ++$count;
        }
        $this->em->flush();

        $io->success(\sprintf('%d MCP token(s) regenerated.', $count));

        return Command::SUCCESS;
    }
}
