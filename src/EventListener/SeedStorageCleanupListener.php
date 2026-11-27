<?php

namespace App\EventListener;

use App\Service\Storage\UnreferencedStoredFiles;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Filesystem\Exception\IOException;

/**
 * After a successful doctrine:fixtures:load (dev seed, README "Demo data"), deletes the stored
 * files (attachments, avatars) that the reloaded database no longer references, so emptying the
 * database does not leave the files of the previous data behind.
 *
 * It only runs when the fixtures really loaded: AppFixtures calls fixturesLoaded(), and the
 * command must succeed without --dry-run (rolled back). A declined confirmation, a dry run or a
 * failed load (rolled back) deletes nothing; --append keeps the files of the rows it kept. A file
 * that cannot be deleted is reported as a warning: the data is committed by then.
 */
#[AsEventListener(event: ConsoleEvents::TERMINATE)]
final class SeedStorageCleanupListener
{
    public const string COMMAND = 'doctrine:fixtures:load';

    private bool $fixturesLoaded = false;

    public function __construct(private readonly UnreferencedStoredFiles $storedFiles)
    {
    }

    public function fixturesLoaded(): void
    {
        $this->fixturesLoaded = true;
    }

    public function __invoke(ConsoleTerminateEvent $event): void
    {
        $loaded = $this->fixturesLoaded;
        $this->fixturesLoaded = false;
        $input = $event->getInput();
        if (!$loaded
            || self::COMMAND !== $event->getCommand()?->getName()
            || Command::SUCCESS !== $event->getExitCode()
            || ($input->hasOption('dry-run') && $input->getOption('dry-run'))) {
            return;
        }

        try {
            $deleted = $this->storedFiles->delete();
            $event->getOutput()->writeln(\sprintf('  > deleted %d stored file(s) no longer referenced', $deleted));
        } catch (IOException $e) {
            $event->getOutput()->writeln(\sprintf('<comment>  > stored files cleanup interrupted: %s</comment>', $e->getMessage()));
        }
    }
}
