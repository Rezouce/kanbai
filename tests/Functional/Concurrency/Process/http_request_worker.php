<?php

/*
 * Worker process of App\Tests\Functional\Concurrency\RealConcurrentRequestsTest (TASK 136).
 *
 * Not a test (no *Test.php suffix, never loaded by PHPUnit): run by the test in a separate PHP
 * process, so that two HTTP requests really run at the same time, each one in its own process,
 * with its own kernel and its own database connection, on the real test database (no DAMA
 * transaction: the DAMA static connection is only enabled by the PHPUnit extension).
 *
 * Usage: php http_request_worker.php <base64 of a JSON spec>
 *   spec: {"email", "password", "method", "uri", "body": array|null, "goFile", "timeout": seconds}
 *
 * Protocol (stdout, one line each):
 * 1. boots the test kernel, logs in (POST /api/login) and prints "READY";
 * 2. waits until the file "goFile" exists (barrier set by the test);
 * 3. sends the request and prints "RESULT <json>" with {"status": int, "body": string}.
 * Any failure is written on stderr with a non-zero exit code.
 */

use App\Kernel;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Dotenv\Dotenv;

$projectDir = dirname(__DIR__, 4);
require $projectDir.'/vendor/autoload.php';

$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'test';
putenv('APP_ENV=test');
(new Dotenv())->bootEnv($projectDir.'/.env');

$fail = static function (string $message, int $code = 1): never {
    fwrite(\STDERR, $message."\n");
    exit($code);
};

$encoded = $argv[1] ?? $fail('Missing spec argument.', 2);
$decoded = base64_decode($encoded, true);
if (false === $decoded) {
    $fail('The spec is not valid base64.', 2);
}
/** @var array{email: string, password: string, method: string, uri: string, body: array<mixed>|null, goFile: string, timeout: int|float} $spec */
$spec = json_decode($decoded, true, 512, \JSON_THROW_ON_ERROR);

$kernel = new Kernel('test', (bool) ($_SERVER['APP_DEBUG'] ?? false));
$kernel->boot();
/** @var KernelBrowser $client */
$client = $kernel->getContainer()->get('test.client');
// Same kernel for the login and the request: no reboot (and no new connection) between them, so
// that the request starts right after the barrier.
$client->disableReboot();

$client->jsonRequest('POST', '/api/login', ['email' => $spec['email'], 'password' => $spec['password']]);
if (200 !== $client->getResponse()->getStatusCode()) {
    $fail('Login failed for '.$spec['email'].': '.$client->getResponse()->getStatusCode().' '.$client->getResponse()->getContent(), 3);
}

fwrite(\STDOUT, "READY\n");
fflush(\STDOUT);

$deadline = microtime(true) + (float) $spec['timeout'];
while (!is_file($spec['goFile'])) {
    if (microtime(true) > $deadline) {
        $fail('Timeout while waiting for the go file '.$spec['goFile'].'.', 4);
    }
    usleep(2_000);
    clearstatcache(true, $spec['goFile']);
}

if (null === $spec['body']) {
    $client->request($spec['method'], $spec['uri']);
} else {
    $client->jsonRequest($spec['method'], $spec['uri'], $spec['body']);
}

$response = $client->getResponse();
fwrite(\STDOUT, 'RESULT '.json_encode(['status' => $response->getStatusCode(), 'body' => (string) $response->getContent()], \JSON_THROW_ON_ERROR)."\n");
fflush(\STDOUT);
$kernel->shutdown();
exit(0);
