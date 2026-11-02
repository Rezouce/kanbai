<?php

namespace App\Dto;

/**
 * JSON of GET /api/me/settings: {"id", "email", "name", "avatar", "mcpToken"}.
 *
 * The only response carrying the clear MCP token (displayed read-only to its owner);
 * every other developer representation is DeveloperView.
 */
final readonly class AccountSettingsView
{
    public function __construct(
        public int $id,
        public string $email,
        public string $name,
        public ?string $avatar,
        #[\SensitiveParameter]
        public string $mcpToken,
    ) {
    }

    public static function fromView(DeveloperView $view, #[\SensitiveParameter] string $mcpToken): self
    {
        return new self($view->id, $view->email, $view->name, $view->avatar, $mcpToken);
    }
}
