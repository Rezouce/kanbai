<?php

namespace App\Service\PasswordReset;

use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Limits the password reset requests per email and per client IP (TASK 173), so that
 * nobody can flood an account with emails (each request invalidates the previous link).
 */
final readonly class PasswordResetRateLimiter
{
    public function __construct(
        #[Target('passwordResetEmailLimiter')] private RateLimiterFactoryInterface $emailLimiter,
        #[Target('passwordResetIpLimiter')] private RateLimiterFactoryInterface $ipLimiter,
    ) {
    }

    /**
     * Consumes one request from both limiters (both are always consumed).
     *
     * @return bool false when the request must be dropped silently
     */
    public function consume(string $email, ?string $clientIp): bool
    {
        $emailAccepted = $this->emailLimiter->create(mb_strtolower(trim($email)))->consume()->isAccepted();
        $ipAccepted = $this->ipLimiter->create($clientIp ?? 'unknown')->consume()->isAccepted();

        return $emailAccepted && $ipAccepted;
    }
}
