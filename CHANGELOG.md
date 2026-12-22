# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.1.0] - Unreleased

### Added
- ES256 JWT verification with JWKS caching, key rotation (`kid` refresh with rate limit and 24h fallback), and `jti` anti-replay protection (`TokenVerifier`, `JwksProvider`, `VerifyMcnToken` middleware).
- Tool registration and auto-discovery (`Mcn::tool`, `McnTool` subclasses) with schema validation, risk annotations (`read`, `write`, `destructive`), and `ToolExecutor`.
- JSON-RPC 2.0 Streamable HTTP transport (`POST /mcn/mcp`) with `initialize`, `tools/list`, `tools/call`, idempotency key caching, in-flight conflict detection, timeout, and result size limits.
- Host token endpoint (`GET /mcn/token`) issuing short-lived ES256 JWTs for authenticated users.
- Artisan commands: `mcn:install`, `mcn:keys`, `mcn:tools`, and `mcn:doctor`.
- Structured JSON `mcn` audit logger with SHA-256 hashed write tool arguments.
- Orchestra Testbench workbench and pinned Protocol v1 conformance suite (`conformance/`).
