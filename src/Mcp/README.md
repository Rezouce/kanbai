# Mcp

MCP server for AI agents (TASK 059+, via `symfony/mcp-bundle`, not installed yet).

MCP tools are thin adapters: they authenticate the developer, map input to the
same application services (`src/Service`) used by the JSON API, and never access
Doctrine repositories or tables directly. See `docs/architecture.md`.
