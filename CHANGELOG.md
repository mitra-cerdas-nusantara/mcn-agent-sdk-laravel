# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Changed
- The README installs the package over HTTPS from the public repository, with no SSH key or GitHub token.

## [0.1.1] - 2026-12-24

### Added
- `MCN_APP_SECRET` (`<key ID>.<secret>` from the MCN dashboard) signs host tokens with HS256 and takes precedence over `MCN_PRIVATE_KEY`, which is now optional. `mcn:doctor` checks its format.
- Bot tokens (`mcn-bot+jwt`): handlers receive a `BotPrincipal`, without a row in the tenant's users table.
- `allowBot()` per tool (closed to bots by default), the `bot` annotation in `tools/list`, a Bot column in `mcn:tools`, and `actor`, `mcn_user`, `mcn_username` in the audit log.
- Guest tokens (`mcn-guest+jwt`) for widget visitors who are not signed in, with `actor: guest` in the audit log.
- `allowGuest()` per `read` tool (closed to guests by default), the `guest` annotation in `tools/list`, and a Guest column in `mcn:tools`.
- Laravel 13 support.

### Fixed
- `/mcn/token` loads the session, so cookie logins with a session guard such as `web` are recognized.

### Changed
- User tokens whose `sub` starts with `mcn:bot:` or `mcn:guest:` are rejected.
- Idempotency keys are scoped to `sub`, so two actors never receive each other's results.

## [0.1.0] - 2026-12-23

### Added
- ES256 JWT verification with JWKS caching, key rotation (`kid` refresh with rate limit and 24h fallback), and `jti` anti-replay protection (`TokenVerifier`, `JwksProvider`, `VerifyMcnToken` middleware).
- Tool registration and auto-discovery (`Mcn::tool`, `McnTool` subclasses) with schema validation, risk annotations (`read`, `write`, `destructive`), and `ToolExecutor`.
- JSON-RPC 2.0 Streamable HTTP transport (`POST /mcn/mcp`) with `initialize`, `tools/list`, `tools/call`, idempotency key caching, in-flight conflict detection, timeout, and result size limits.
- Host token endpoint (`GET /mcn/token`) issuing short-lived ES256 JWTs for authenticated users.
- Artisan commands: `mcn:install`, `mcn:keys`, `mcn:tools`, and `mcn:doctor`.
- Structured JSON `mcn` audit logger with SHA-256 hashed write tool arguments.
- Orchestra Testbench workbench and pinned Protocol v1 conformance suite (`conformance/`).

- `scripts/serve-workbench.ps1` / `.sh` to serve the workbench with the `MCN_*` environment and a file-based SQLite database, and an `app.debug`-only config summary on the workbench `/` route.

### Fixed
- Workbench HTTP requests ignored `MCN_*` variables when served with `testbench serve` (`env()` empty under `variables_order=GPCS`).
- `initialize` accepts dated MCP protocol versions (up to `2025-11-25`) and echoes the requested one; `notifications/initialized` is answered with `202 Accepted`, including for service tokens.

### Changed
- Renamed environment variables for clarity: `MCN_URL` (replaces `MCN_ISSUER`), `MCN_ENDPOINT_URL` (replaces `MCN_AUDIENCE`, optional, defaults to `{APP_URL}/{route_prefix}/mcp`), `MCN_APP_ID` (replaces `MCN_APP_PUBLIC_ID`), `MCN_PRIVATE_KEY` (replaces `MCN_HOST_TOKEN_KEY`), and `MCN_KEY_ID` (replaces `MCN_HOST_TOKEN_KID`).
