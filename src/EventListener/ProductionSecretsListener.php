<?php

namespace App\EventListener;

use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * TASK 078: refuses to serve requests or run console commands (Messenger worker included) in "prod" when APP_SECRET or MCP_TOKEN_ENCRYPTION_KEY is
 * empty, a placeholder, or one of the values that were once committed to the repository.
 * Exposed values are compared by SHA-256 so that this file does not contain them.
 */
#[AsEventListener(event: KernelEvents::REQUEST, method: 'onRequest', priority: 4096)]
#[AsEventListener(event: ConsoleEvents::COMMAND, method: 'onConsoleCommand', priority: 4096)]
final readonly class ProductionSecretsListener
{
    private const array EXPOSED_DIGESTS = [
        '9e3c60c037c755d3477ed12c4df78dfad5633d960767c4950a986a91653c78a7',
        'e822aecc083fb6506663de35b92229c0fd0d121c884c1ef2916d01578a9314b5',
        '128f7cbc6573391870fe8d275ea82de0555c0ac8166043111e7078f92cfaf5c8',
        '7857dd89c3f1e0be177a14384bd568dfce55c906a00bb84a7210bfd06ef9ee2f',
    ];

    public function __construct(
        #[Autowire('%kernel.environment%')]
        private string $environment,
        #[Autowire('%env(APP_SECRET)%')]
        private string $appSecret,
        #[Autowire('%env(MCP_TOKEN_ENCRYPTION_KEY)%')]
        private string $mcpKey,
    ) {
    }

    public function onRequest(RequestEvent $event): void
    {
        $this->verify();
    }

    public function onConsoleCommand(ConsoleCommandEvent $event): void
    {
        $this->verify();
    }

    private function verify(): void
    {
        if ('prod' !== $this->environment) {
            return;
        }

        $this->check('APP_SECRET', $this->appSecret, false);
        $this->check('MCP_TOKEN_ENCRYPTION_KEY', $this->mcpKey, true);
    }

    private function check(string $name, string $value, bool $hex64): void
    {
        $problem = null;
        if ('' === trim($value)) {
            $problem = 'is empty';
        } elseif (str_starts_with($value, '__') || str_contains($value, 'ChangeMe') || str_contains($value, 'CHANGE_ME')) {
            $problem = 'is a placeholder';
        } elseif (\in_array(hash('sha256', $value), self::EXPOSED_DIGESTS, true)) {
            $problem = 'is a value that was committed to the repository';
        } elseif ($hex64 && 1 !== preg_match('/^[0-9a-f]{64}$/i', $value)) {
            $problem = 'must be 64 hexadecimal characters';
        }

        if (null !== $problem) {
            throw new \LogicException(\sprintf('%s %s: generate a new secret and define it outside the repository (see docs/deployment.md, "Rotating the secrets").', $name, $problem));
        }
    }
}
