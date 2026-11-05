# MCP server for AI agents

Kanbai exposes a [Model Context Protocol](https://modelcontextprotocol.io) server so that AI
agents can work on tasks. It is provided by `symfony/mcp-bundle` (Streamable HTTP transport)
and runs in the same Symfony kernel as the JSON API.

## Endpoint

| | |
| --- | --- |
| URL | `https://<internal host>/mcp` (path set in `config/packages/mcp.yaml`) |
| Protocol | MCP over Streamable HTTP (JSON-RPC 2.0), `POST /mcp` |
| Server name | `kanbai` |
| Methods | `GET`, `POST`, `DELETE`, `OPTIONS` (the bundle's transport; `GET` and `DELETE` also need a token) |

Required request headers: `Content-Type: application/json`,
`Accept: application/json, text/event-stream`, and the `Authorization` header below.

## Authentication

Every request acts on behalf of **one developer**, identified by their **personal MCP token**.

- The token is shown read-only in the account settings (`GET /api/me/settings`, field
  `mcpToken`). It is generated when the account is created and cannot be revoked by the developer.
- Send it on every request as a Bearer token:

  ```
  Authorization: Bearer <your-mcp-token>
  ```

- The token is never accepted in the URL or the body.
- The firewall (`mcp` in `config/packages/security.yaml`, authenticator
  `App\Security\McpTokenAuthenticator`) resolves the token with `App\Service\Developer\McpTokenManager`.
  The request is then associated with that developer. The identity cannot be changed through MCP.
- The endpoint is stateless: no PHP session and no session cookie.

Refusals (no tool runs):

| Case | Status | Body |
| --- | --- | --- |
| No `Authorization` header, or not a `Bearer` scheme | 401 | `{"error": "Authentication required."}` |
| Unknown token, empty token, or a token replaced by a newer one | 401 | `{"error": "Invalid MCP token."}` |
| Token of a deactivated developer | 401 | `{"error": "Invalid MCP token."}` |

Deactivating an account cuts its MCP access immediately. Reactivating it restores access with the
same token.

## Deployment on the internal network

- The endpoint is served by the same application as the web interface. Put it behind the internal
  reverse proxy with TLS: the token is a bearer credential.
- **DNS rebinding protection**: the server only answers the host names listed in `MCP_ALLOWED_HOSTS`
  (comma-separated, no port). The default is `localhost`. Add the internal name agents use:

  ```
  MCP_ALLOWED_HOSTS=localhost,kanbai.internal
  ```

  Set it in `.env.local` or as a real environment variable, not in the committed `.env`.
- `MCP_TOKEN_ENCRYPTION_KEY` must be set to a production secret (see `docs/deployment.md`). Tokens
  are stored as SHA-256 hashes plus an encrypted copy; changing this key makes the copies unreadable.
- Tokens and their encrypted copies are never logged.

## Connecting an agent

Example configuration for an MCP client that supports HTTP servers with headers:

```json
{
  "mcpServers": {
    "kanbai": {
      "type": "http",
      "url": "https://kanbai.internal/mcp",
      "headers": {
        "Authorization": "Bearer <your-mcp-token>"
      }
    }
  }
}
```

Quick check with curl (should return the server information, with a `serverInfo` named `kanbai`):

```bash
curl -i -X POST https://kanbai.internal/mcp \
  -H "Authorization: Bearer <your-mcp-token>" \
  -H "Content-Type: application/json" \
  -H "Accept: application/json, text/event-stream" \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"curl","version":"1.0.0"}}}'
```

## Tools

No tool is exposed yet: the tools are added by the MCP tasks (preparation, task creation, transitions,
comments). Each tool is a thin adapter over the application services in `src/Service`, the same services
the web API uses, so the business rules and their refusals are identical in both interfaces.

Tools will be documented here as they are added: name, input, output, and the refusals an agent
can receive. Until then the registry is `'*'` (`config/packages/mcp.yaml`). Once the first tool exists,
restrict it to the application's MCP namespace (`'App\Mcp\'`), so that only Kanbai's tools are exposed.
