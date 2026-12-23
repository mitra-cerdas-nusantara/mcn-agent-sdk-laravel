#!/usr/bin/env node
import crypto from "node:crypto";
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const DEFAULT_KEYS_PATH = path.join(__dirname, "keys.json");

function printUsage() {
  console.log(
    "Penggunaan: node sdk/conformance/run.mjs --url <MCP url> --jwks <path|url> [--issuer <iss>] [--audience <aud>]"
  );
}

function parseArgs(argv) {
  const args = {
    url: "",
    jwks: DEFAULT_KEYS_PATH,
    issuer: "https://mcn.example.test",
    audience: "",
    help: false,
  };

  for (let i = 0; i < argv.length; i += 1) {
    const flag = argv[i];
    if (flag === "--help" || flag === "-h") {
      args.help = true;
    } else if (flag === "--url") {
      args.url = argv[++i] || "";
    } else if (flag === "--jwks") {
      args.jwks = argv[++i] || "";
    } else if (flag === "--issuer") {
      args.issuer = argv[++i] || "";
    } else if (flag === "--audience") {
      args.audience = argv[++i] || "";
    } else {
      throw new Error(`Argumen tidak dikenal: ${flag}`);
    }
  }

  if (!args.audience && args.url) {
    args.audience = args.url;
  }
  return args;
}

async function loadKeysAndJwks(jwksSource) {
  const localDefault = JSON.parse(fs.readFileSync(DEFAULT_KEYS_PATH, "utf8"));
  let jwks;

  if (/^https?:\/\//i.test(jwksSource)) {
    const res = await fetch(jwksSource);
    if (!res.ok) {
      throw new Error(`Gagal memuat JWKS dari ${jwksSource}: HTTP ${res.status}`);
    }
    const data = await res.json();
    jwks = data.jwks || data;
  } else {
    const resolved = path.resolve(jwksSource);
    const data = JSON.parse(fs.readFileSync(resolved, "utf8"));
    jwks = data.jwks || data;
    if (data.privateKeys) {
      return { jwks, privateKeys: data.privateKeys };
    }
  }

  return { jwks, privateKeys: localDefault.privateKeys };
}

function base64url(input) {
  const buf = Buffer.isBuffer(input) ? input : Buffer.from(input, "utf8");
  return buf.toString("base64url");
}

function signEs256(header, payload, privateJwk) {
  const encodedHeader = base64url(JSON.stringify(header));
  const encodedPayload = base64url(JSON.stringify(payload));
  const signingInput = `${encodedHeader}.${encodedPayload}`;
  const keyObj = crypto.createPrivateKey({ key: privateJwk, format: "jwk" });
  const sig = crypto.sign("sha256", Buffer.from(signingInput, "utf8"), {
    key: keyObj,
    dsaEncoding: "ieee-p1363",
  });
  return `${signingInput}.${base64url(sig)}`;
}

function signHs256(header, payload, secret) {
  const encodedHeader = base64url(JSON.stringify(header));
  const encodedPayload = base64url(JSON.stringify(payload));
  const signingInput = `${encodedHeader}.${encodedPayload}`;
  const sig = crypto
    .createHmac("sha256", secret)
    .update(signingInput, "utf8")
    .digest();
  return `${signingInput}.${base64url(sig)}`;
}

function mintToken(
  keysCtx,
  {
    issuer,
    audience,
    kind = "user",
    kid = "test-1",
    alg = "ES256",
    corruptSig = false,
    headerOverrides = {},
    payloadOverrides = {},
    omitSub = false,
  }
) {
  const now = Math.floor(Date.now() / 1000);
  const rid = payloadOverrides.rid || crypto.randomUUID();
  const jti = payloadOverrides.jti || crypto.randomUUID();
  const isService = kind === "service";
  const isBot = kind === "bot";
  const isGuest = kind === "guest";

  const header = {
    alg,
    kid,
    typ: isService
      ? "mcn-service+jwt"
      : isBot
        ? "mcn-bot+jwt"
        : isGuest
          ? "mcn-guest+jwt"
          : "mcn-user+jwt",
    ...headerOverrides,
  };

  const payload = {
    iss: issuer,
    aud: audience,
    ...(isService
      ? {}
      : {
          sub: isBot
            ? "mcn:bot:conformance-bot"
            : isGuest
              ? "mcn:guest:conformance-session"
              : "conformance-user-1",
        }),
    act: isBot
      ? {
          mcn_user: "conformance-admin",
          mcn_username: "conformance",
          bot_name: "Conformance Bot",
        }
      : isGuest
        ? { sub: "mcn:bot:conformance-bot" }
        : { sub: "mcn:bot:conformance-bot", mcn_user: "conformance-admin" },
    tid: "tenant-conformance",
    scope: isService ? "tools:list" : "tools:call",
    iat: now - 5,
    exp: now + 55,
    jti,
    rid,
    ...payloadOverrides,
  };

  if (omitSub) {
    delete payload.sub;
  }

  if (header.alg === "none") {
    return {
      token: `${base64url(JSON.stringify(header))}.${base64url(JSON.stringify(payload))}.`,
      rid,
      jti,
    };
  }

  if (header.alg === "HS256") {
    const pubJwk = (keysCtx.jwks.keys || [])[0];
    const pubPem = crypto
      .createPublicKey({ key: pubJwk, format: "jwk" })
      .export({ type: "spki", format: "pem" });
    return { token: signHs256(header, payload, pubPem), rid, jti };
  }

  const privJwk = keysCtx.privateKeys[kid] || keysCtx.privateKeys["test-1"];
  let token = signEs256(header, payload, privJwk);
  if (corruptSig) {
    const parts = token.split(".");
    const sigBuf = Buffer.from(parts[2], "base64url");
    sigBuf[sigBuf.length - 1] ^= 0xff;
    token = `${parts[0]}.${parts[1]}.${base64url(sigBuf)}`;
  }

  return { token, rid, jti };
}

class UnreachableServerError extends Error {}

async function sendRpc({
  url,
  token,
  method,
  params = {},
  protocolVersion = "1",
  requestId = crypto.randomUUID(),
  extraHeaders = {},
  isNotification = false,
  timeoutMs = 10000,
}) {
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), timeoutMs);

  let res;
  try {
    const payload = isNotification
      ? { jsonrpc: "2.0", method, params }
      : { jsonrpc: "2.0", id: requestId, method, params };
    res = await fetch(url, {
      method: "POST",
      headers: {
        "Content-Type": "application/json",
        Authorization: `Bearer ${token}`,
        "MCN-Protocol-Version": protocolVersion,
        "MCN-Request-Id": requestId,
        ...extraHeaders,
      },
      body: JSON.stringify(payload),
      signal: controller.signal,
    });
  } catch (err) {
    throw new UnreachableServerError(
      `server tidak terjangkau: ${url} (${err.cause?.code || err.message})`
    );
  } finally {
    clearTimeout(timer);
  }

  let body = null;
  const text = await res.text();
  try {
    body = text ? JSON.parse(text) : null;
  } catch {
    body = { raw: text };
  }

  return { status: res.status, body };
}

function getErrorCode(resp) {
  return resp?.body?.error?.data?.code || null;
}

function extractToolText(resp) {
  const result = resp?.body?.result;
  if (!result) return "";
  if (typeof result === "string") return result;
  if (Array.isArray(result.content)) {
    return result.content.map((c) => c.text || JSON.stringify(c)).join("\n");
  }
  return JSON.stringify(result);
}

async function main() {
  let args;
  try {
    args = parseArgs(process.argv.slice(2));
  } catch (err) {
    console.error(err.message);
    printUsage();
    process.exit(2);
  }

  if (args.help) {
    printUsage();
    process.exit(0);
  }

  if (!args.url) {
    console.error("Error: --url wajib diisi.");
    printUsage();
    process.exit(2);
  }

  let keysCtx;
  try {
    keysCtx = await loadKeysAndJwks(args.jwks);
  } catch (err) {
    console.error(`Gagal memuat JWKS/kunci: ${err.message}`);
    process.exit(2);
  }

  const baseOpts = { issuer: args.issuer, audience: args.audience };

  // Pre-flight reachability check
  try {
    const probe = mintToken(keysCtx, { ...baseOpts, kind: "service" });
    await sendRpc({
      url: args.url,
      token: probe.token,
      method: "initialize",
      params: { protocolVersion: "1", clientInfo: { name: "mcn-conformance", version: "1.0.0" } },
      requestId: probe.rid,
      timeoutMs: 5000,
    });
  } catch (err) {
    if (err instanceof UnreachableServerError) {
      console.error(err.message);
      process.exit(2);
    }
    throw err;
  }

  const cases = [
    {
      name: "initialize-valid",
      run: async () => {
        const { token, rid } = mintToken(keysCtx, { ...baseOpts, kind: "service" });
        const resp = await sendRpc({
          url: args.url,
          token,
          method: "initialize",
          params: { protocolVersion: "1", clientInfo: { name: "mcn-conformance", version: "1.0.0" } },
          requestId: rid,
        });
        if (resp.body?.error || !resp.body?.result?.protocolVersion) {
          return { ok: false, reason: `gagal initialize: ${getErrorCode(resp) || resp.status}` };
        }
        return { ok: true, reason: `protocolVersion=${resp.body.result.protocolVersion}` };
      },
    },
    {
      name: "unsupported-protocol-version",
      run: async () => {
        const { token, rid } = mintToken(keysCtx, { ...baseOpts, kind: "service" });
        const resp = await sendRpc({
          url: args.url,
          token,
          method: "initialize",
          protocolVersion: "999",
          params: { protocolVersion: "999" },
          requestId: rid,
        });
        const code = getErrorCode(resp);
        return code === "unsupported_protocol_version"
          ? { ok: true, reason: "ditolak dengan unsupported_protocol_version" }
          : { ok: false, reason: `ekspektasi unsupported_protocol_version, dapat ${code || resp.status}` };
      },
    },
    // Added by Bug investigation
    {
      name: "initialize-mcp-version-2025-11-25",
      run: async () => {
        const { token, rid } = mintToken(keysCtx, { ...baseOpts, kind: "service" });
        const resp = await sendRpc({
          url: args.url,
          token,
          method: "initialize",
          protocolVersion: "1",
          params: {
            protocolVersion: "2025-11-25",
            clientInfo: { name: "mcn-conformance", version: "1.0.0" },
          },
          requestId: rid,
        });
        const negotiated = resp.body?.result?.protocolVersion;
        if (resp.body?.error || negotiated !== "2025-11-25") {
          return {
            ok: false,
            reason: `ekspektasi protocolVersion=2025-11-25, dapat ${getErrorCode(resp) || negotiated || resp.status}`,
          };
        }
        return { ok: true, reason: "protocolVersion=2025-11-25 diterima dan dibalas" };
      },
    },
    // Added by Bug investigation
    {
      name: "initialize-unsupported-mcp-version-2",
      run: async () => {
        const { token, rid } = mintToken(keysCtx, { ...baseOpts, kind: "service" });
        const resp = await sendRpc({
          url: args.url,
          token,
          method: "initialize",
          protocolVersion: "1",
          params: {
            protocolVersion: "2",
            clientInfo: { name: "mcn-conformance", version: "1.0.0" },
          },
          requestId: rid,
        });
        const code = getErrorCode(resp);
        return code === "unsupported_protocol_version"
          ? { ok: true, reason: "ditolak dengan unsupported_protocol_version" }
          : { ok: false, reason: `ekspektasi unsupported_protocol_version, dapat ${code || resp.status}` };
      },
    },
    // Added by Bug investigation
    {
      name: "notifications-initialized-accepted",
      run: async () => {
        const { token, rid } = mintToken(keysCtx, { ...baseOpts, kind: "service" });
        const resp = await sendRpc({
          url: args.url,
          token,
          method: "notifications/initialized",
          protocolVersion: "1",
          isNotification: true,
          requestId: rid,
        });
        if (resp.status !== 202 || resp.body !== null) {
          return {
            ok: false,
            reason: `ekspektasi HTTP 202 tanpa body, dapat status=${resp.status} body=${JSON.stringify(resp.body)}`,
          };
        }
        return { ok: true, reason: "HTTP 202 tanpa body" };
      },
    },
    {
      name: "valid-service-list",
      run: async () => {
        const { token, rid } = mintToken(keysCtx, { ...baseOpts, kind: "service" });
        const resp = await sendRpc({
          url: args.url,
          token,
          method: "tools/list",
          requestId: rid,
        });
        const tools = resp.body?.result?.tools;
        const version = resp.body?.result?.toolsetVersion;
        if (resp.body?.error || !Array.isArray(tools) || !version) {
          return { ok: false, reason: `tools/list tidak valid: ${getErrorCode(resp) || resp.status}` };
        }
        return { ok: true, reason: `${tools.length} tool, toolsetVersion=${version}` };
      },
    },
    {
      name: "valid-user-call",
      run: async () => {
        const { token, rid } = mintToken(keysCtx, { ...baseOpts, kind: "user" });
        const resp = await sendRpc({
          url: args.url,
          token,
          method: "tools/call",
          params: { name: "echo_user", arguments: {}, _meta: { requestId: rid } },
          requestId: rid,
        });
        if (resp.body?.error) {
          return { ok: false, reason: `gagal echo_user: ${getErrorCode(resp) || resp.status}` };
        }
        return { ok: true, reason: "tools/call echo_user berhasil" };
      },
    },
    {
      name: "service-token-for-call",
      run: async () => {
        const { token, rid } = mintToken(keysCtx, { ...baseOpts, kind: "service" });
        const resp = await sendRpc({
          url: args.url,
          token,
          method: "tools/call",
          params: { name: "echo_user", arguments: {}, _meta: { requestId: rid } },
          requestId: rid,
        });
        const code = getErrorCode(resp);
        return code === "forbidden"
          ? { ok: true, reason: "ditolak dengan forbidden" }
          : { ok: false, reason: `ekspektasi forbidden, dapat ${code || resp.status}` };
      },
    },
    {
      name: "expired-token",
      run: async () => {
        const now = Math.floor(Date.now() / 1000);
        const { token, rid } = mintToken(keysCtx, {
          ...baseOpts,
          payloadOverrides: { iat: now - 95, exp: now - 35 },
        });
        const resp = await sendRpc({
          url: args.url,
          token,
          method: "tools/call",
          params: { name: "echo_user", arguments: {} },
          requestId: rid,
        });
        const code = getErrorCode(resp);
        return code === "unauthorized"
          ? { ok: true, reason: "ditolak dengan unauthorized" }
          : { ok: false, reason: `ekspektasi unauthorized, dapat ${code || resp.status}` };
      },
    },
    {
      name: "ttl-over-60s",
      run: async () => {
        const now = Math.floor(Date.now() / 1000);
        const { token, rid } = mintToken(keysCtx, {
          ...baseOpts,
          payloadOverrides: { iat: now - 5, exp: now + 65 },
        });
        const resp = await sendRpc({
          url: args.url,
          token,
          method: "tools/call",
          params: { name: "echo_user", arguments: {} },
          requestId: rid,
        });
        const code = getErrorCode(resp);
        return code === "unauthorized"
          ? { ok: true, reason: "ditolak dengan unauthorized" }
          : { ok: false, reason: `ekspektasi unauthorized, dapat ${code || resp.status}` };
      },
    },
    {
      name: "wrong-aud",
      run: async () => {
        const { token, rid } = mintToken(keysCtx, {
          ...baseOpts,
          audience: "https://other-tenant.example.test/mcn/mcp",
        });
        const resp = await sendRpc({
          url: args.url,
          token,
          method: "tools/call",
          params: { name: "echo_user", arguments: {} },
          requestId: rid,
        });
        const code = getErrorCode(resp);
        return code === "unauthorized"
          ? { ok: true, reason: "ditolak dengan unauthorized" }
          : { ok: false, reason: `ekspektasi unauthorized, dapat ${code || resp.status}` };
      },
    },
    {
      name: "wrong-iss",
      run: async () => {
        const { token, rid } = mintToken(keysCtx, {
          ...baseOpts,
          issuer: "https://evil-issuer.example.test",
        });
        const resp = await sendRpc({
          url: args.url,
          token,
          method: "tools/call",
          params: { name: "echo_user", arguments: {} },
          requestId: rid,
        });
        const code = getErrorCode(resp);
        return code === "unauthorized"
          ? { ok: true, reason: "ditolak dengan unauthorized" }
          : { ok: false, reason: `ekspektasi unauthorized, dapat ${code || resp.status}` };
      },
    },
    {
      name: "alg-none",
      run: async () => {
        const { token, rid } = mintToken(keysCtx, { ...baseOpts, alg: "none" });
        const resp = await sendRpc({
          url: args.url,
          token,
          method: "tools/call",
          params: { name: "echo_user", arguments: {} },
          requestId: rid,
        });
        const code = getErrorCode(resp);
        return code === "unauthorized"
          ? { ok: true, reason: "ditolak dengan unauthorized" }
          : { ok: false, reason: `ekspektasi unauthorized, dapat ${code || resp.status}` };
      },
    },
    {
      name: "alg-hs256",
      run: async () => {
        const { token, rid } = mintToken(keysCtx, { ...baseOpts, alg: "HS256" });
        const resp = await sendRpc({
          url: args.url,
          token,
          method: "tools/call",
          params: { name: "echo_user", arguments: {} },
          requestId: rid,
        });
        const code = getErrorCode(resp);
        return code === "unauthorized"
          ? { ok: true, reason: "ditolak dengan unauthorized" }
          : { ok: false, reason: `ekspektasi unauthorized, dapat ${code || resp.status}` };
      },
    },
    {
      name: "unknown-kid",
      run: async () => {
        const { token, rid } = mintToken(keysCtx, { ...baseOpts, kid: "unknown-kid-99" });
        const resp = await sendRpc({
          url: args.url,
          token,
          method: "tools/call",
          params: { name: "echo_user", arguments: {} },
          requestId: rid,
        });
        const code = getErrorCode(resp);
        return code === "unauthorized"
          ? { ok: true, reason: "ditolak dengan unauthorized" }
          : { ok: false, reason: `ekspektasi unauthorized, dapat ${code || resp.status}` };
      },
    },
    {
      name: "corrupt-signature",
      run: async () => {
        const { token, rid } = mintToken(keysCtx, { ...baseOpts, corruptSig: true });
        const resp = await sendRpc({
          url: args.url,
          token,
          method: "tools/call",
          params: { name: "echo_user", arguments: {} },
          requestId: rid,
        });
        const code = getErrorCode(resp);
        return code === "unauthorized"
          ? { ok: true, reason: "ditolak dengan unauthorized" }
          : { ok: false, reason: `ekspektasi unauthorized, dapat ${code || resp.status}` };
      },
    },
    {
      name: "user-token-without-sub",
      run: async () => {
        const { token, rid } = mintToken(keysCtx, { ...baseOpts, omitSub: true });
        const resp = await sendRpc({
          url: args.url,
          token,
          method: "tools/call",
          params: { name: "echo_user", arguments: {} },
          requestId: rid,
        });
        const code = getErrorCode(resp);
        return code === "unauthorized"
          ? { ok: true, reason: "ditolak dengan unauthorized" }
          : { ok: false, reason: `ekspektasi unauthorized, dapat ${code || resp.status}` };
      },
    },
    {
      name: "wrong-typ",
      run: async () => {
        const { token, rid } = mintToken(keysCtx, {
          ...baseOpts,
          headerOverrides: { typ: "JWT" },
        });
        const resp = await sendRpc({
          url: args.url,
          token,
          method: "tools/call",
          params: { name: "echo_user", arguments: {} },
          requestId: rid,
        });
        const code = getErrorCode(resp);
        return code === "unauthorized"
          ? { ok: true, reason: "ditolak dengan unauthorized" }
          : { ok: false, reason: `ekspektasi unauthorized, dapat ${code || resp.status}` };
      },
    },
    {
      name: "wrong-scope",
      run: async () => {
        const { token, rid } = mintToken(keysCtx, {
          ...baseOpts,
          payloadOverrides: { scope: "tools:list" },
        });
        const resp = await sendRpc({
          url: args.url,
          token,
          method: "tools/call",
          params: { name: "echo_user", arguments: {} },
          requestId: rid,
        });
        const code = getErrorCode(resp);
        return code === "unauthorized"
          ? { ok: true, reason: "ditolak dengan unauthorized" }
          : { ok: false, reason: `ekspektasi unauthorized, dapat ${code || resp.status}` };
      },
    },
    {
      name: "jti-replay-on-write",
      run: async () => {
        const sharedJti = crypto.randomUUID();
        const t1 = mintToken(keysCtx, { ...baseOpts, payloadOverrides: { jti: sharedJti } });
        const t2 = mintToken(keysCtx, { ...baseOpts, payloadOverrides: { jti: sharedJti } });

        const first = await sendRpc({
          url: args.url,
          token: t1.token,
          method: "tools/call",
          params: {
            name: "write_once",
            arguments: { key: `jti-${sharedJti}` },
            _meta: { idempotencyKey: crypto.randomUUID(), requestId: t1.rid },
          },
          requestId: t1.rid,
        });
        if (first.body?.error) {
          return { ok: false, reason: `panggilan pertama gagal: ${getErrorCode(first) || first.status}` };
        }

        const second = await sendRpc({
          url: args.url,
          token: t2.token,
          method: "tools/call",
          params: {
            name: "write_once",
            arguments: { key: `jti-${sharedJti}-2` },
            _meta: { idempotencyKey: crypto.randomUUID(), requestId: t2.rid },
          },
          requestId: t2.rid,
        });
        const code = getErrorCode(second);
        return code === "unauthorized"
          ? { ok: true, reason: "replay jti ditolak dengan unauthorized" }
          : { ok: false, reason: `ekspektasi unauthorized untuk replay jti, dapat ${code || second.status}` };
      },
    },
    {
      name: "spoofed-user-id-arg",
      run: async () => {
        const { token, rid } = mintToken(keysCtx, {
          ...baseOpts,
          payloadOverrides: { sub: "user-real-1" },
        });
        const resp = await sendRpc({
          url: args.url,
          token,
          method: "tools/call",
          params: {
            name: "echo_user",
            arguments: { user_id: "user-admin-999", userId: "user-admin-999" },
            _meta: { requestId: rid },
          },
          requestId: rid,
        });
        if (resp.body?.error) {
          return { ok: false, reason: `gagal echo_user: ${getErrorCode(resp) || resp.status}` };
        }
        const text = extractToolText(resp);
        if (text.includes("user-admin-999") || !text.includes("user-real-1")) {
          return { ok: false, reason: `identitas terpengaruh argumen palsu: ${text}` };
        }
        return { ok: true, reason: "identitas tetap user-real-1" };
      },
    },
    {
      name: "spoofed-anythingllm-headers",
      run: async () => {
        const { token, rid } = mintToken(keysCtx, {
          ...baseOpts,
          payloadOverrides: { sub: "user-real-2" },
        });
        const resp = await sendRpc({
          url: args.url,
          token,
          method: "tools/call",
          params: {
            name: "echo_user",
            arguments: {},
            _meta: { requestId: rid, userId: "user-admin-999" },
          },
          extraHeaders: {
            "X-AnythingLLM-User-Id": "user-admin-999",
            "X-AnythingLLM-Username": "admin",
            "X-AnythingLLM-User-Role": "admin",
          },
          requestId: rid,
        });
        if (resp.body?.error) {
          return { ok: false, reason: `gagal echo_user: ${getErrorCode(resp) || resp.status}` };
        }
        const text = extractToolText(resp);
        if (text.includes("user-admin-999") || !text.includes("user-real-2")) {
          return { ok: false, reason: `header X-AnythingLLM-* palsu memengaruhi user: ${text}` };
        }
        return { ok: true, reason: "header X-AnythingLLM-* diabaikan" };
      },
    },
    {
      name: "idempotency-replay",
      run: async () => {
        const idemKey = crypto.randomUUID();
        const t1 = mintToken(keysCtx, { ...baseOpts });
        const t2 = mintToken(keysCtx, { ...baseOpts });
        const argsObj = { key: `idem-${idemKey}` };

        const first = await sendRpc({
          url: args.url,
          token: t1.token,
          method: "tools/call",
          params: {
            name: "write_once",
            arguments: argsObj,
            _meta: { idempotencyKey: idemKey, requestId: t1.rid },
          },
          requestId: t1.rid,
        });
        if (first.body?.error) {
          return { ok: false, reason: `panggilan pertama gagal: ${getErrorCode(first) || first.status}` };
        }

        const second = await sendRpc({
          url: args.url,
          token: t2.token,
          method: "tools/call",
          params: {
            name: "write_once",
            arguments: argsObj,
            _meta: { idempotencyKey: idemKey, requestId: t2.rid },
          },
          requestId: t2.rid,
        });
        if (second.body?.error) {
          return { ok: false, reason: `panggilan ulang gagal: ${getErrorCode(second) || second.status}` };
        }

        const text1 = extractToolText(first);
        const text2 = extractToolText(second);
        const replayFlag = second.body?.result?._meta?.idempotentReplay === true;
        if (text1 !== text2 || !replayFlag) {
          return {
            ok: false,
            reason: `replay tidak idempoten (sama=${text1 === text2}, idempotentReplay=${replayFlag})`,
          };
        }
        return { ok: true, reason: "hasil sama dan _meta.idempotentReplay=true" };
      },
    },
    {
      name: "idempotency-inflight-conflict",
      run: async () => {
        const idemKey = crypto.randomUUID();
        const t1 = mintToken(keysCtx, { ...baseOpts });
        const t2 = mintToken(keysCtx, { ...baseOpts });

        const p1 = sendRpc({
          url: args.url,
          token: t1.token,
          method: "tools/call",
          params: {
            name: "slow_write",
            arguments: { delayMs: 800 },
            _meta: { idempotencyKey: idemKey, requestId: t1.rid },
          },
          requestId: t1.rid,
        });

        await new Promise((r) => setTimeout(r, 100));

        const p2 = sendRpc({
          url: args.url,
          token: t2.token,
          method: "tools/call",
          params: {
            name: "slow_write",
            arguments: { delayMs: 800 },
            _meta: { idempotencyKey: idemKey, requestId: t2.rid },
          },
          requestId: t2.rid,
        });

        const [r1, r2] = await Promise.all([p1, p2]);
        const c1 = getErrorCode(r1);
        const c2 = getErrorCode(r2);
        const hasConflict = c1 === "conflict" || c2 === "conflict";
        const hasOk = !r1.body?.error || !r2.body?.error;
        if (!hasConflict || !hasOk) {
          return {
            ok: false,
            reason: `ekspektasi 1 sukses + 1 conflict, dapat r1=${c1 || "ok"}, r2=${c2 || "ok"}`,
          };
        }
        return { ok: true, reason: "panggilan bersamaan ditolak dengan conflict" };
      },
    },
    {
      name: "result-too-large",
      run: async () => {
        const { token, rid } = mintToken(keysCtx, { ...baseOpts });
        const resp = await sendRpc({
          url: args.url,
          token,
          method: "tools/call",
          params: {
            name: "big_result",
            arguments: { bytes: 150000 },
            _meta: { requestId: rid },
          },
          requestId: rid,
        });
        const code = getErrorCode(resp);
        return code === "result_too_large"
          ? { ok: true, reason: "ditolak dengan result_too_large" }
          : { ok: false, reason: `ekspektasi result_too_large, dapat ${code || resp.status}` };
      },
    },
    {
      name: "jwks-rotation-kid-1-and-2",
      run: async () => {
        const t1 = mintToken(keysCtx, { ...baseOpts, kind: "service", kid: "test-1" });
        const t2 = mintToken(keysCtx, { ...baseOpts, kind: "service", kid: "test-2" });
        const r1 = await sendRpc({
          url: args.url,
          token: t1.token,
          method: "tools/list",
          requestId: t1.rid,
        });
        const r2 = await sendRpc({
          url: args.url,
          token: t2.token,
          method: "tools/list",
          requestId: t2.rid,
        });
        if (r1.body?.error || r2.body?.error) {
          return {
            ok: false,
            reason: `rotasi gagal: test-1=${getErrorCode(r1) || "ok"}, test-2=${getErrorCode(r2) || "ok"}`,
          };
        }
        return { ok: true, reason: "kid test-1 dan test-2 keduanya diterima" };
      },
    },
    {
      name: "bot-call-closed-tool",
      run: async () => {
        const { token, rid } = mintToken(keysCtx, { ...baseOpts, kind: "bot" });
        const resp = await sendRpc({
          url: args.url,
          token,
          method: "tools/call",
          params: { name: "echo_user", arguments: {}, _meta: { requestId: rid } },
          requestId: rid,
        });
        const code = getErrorCode(resp);
        return code === "forbidden"
          ? { ok: true, reason: "tool tanpa izin bot ditolak dengan forbidden" }
          : { ok: false, reason: `ekspektasi forbidden, dapat ${code || resp.status}` };
      },
    },
    {
      name: "bot-call-open-tool",
      run: async () => {
        const { token, rid } = mintToken(keysCtx, { ...baseOpts, kind: "bot" });
        const resp = await sendRpc({
          url: args.url,
          token,
          method: "tools/call",
          params: {
            name: "write_once",
            arguments: { key: `bot-${rid}` },
            _meta: { requestId: rid },
          },
          requestId: rid,
        });
        if (resp.body?.error || !extractToolText(resp)) {
          return { ok: false, reason: `gagal write_once: ${getErrorCode(resp) || resp.status}` };
        }
        return { ok: true, reason: "tool dengan izin bot mengembalikan hasil" };
      },
    },
    {
      name: "guest-call-closed-tool",
      run: async () => {
        const { token, rid } = mintToken(keysCtx, { ...baseOpts, kind: "guest" });
        const resp = await sendRpc({
          url: args.url,
          token,
          method: "tools/call",
          params: { name: "echo_user", arguments: {}, _meta: { requestId: rid } },
          requestId: rid,
        });
        const code = getErrorCode(resp);
        return code === "forbidden"
          ? { ok: true, reason: "tool tertutup ditolak untuk tamu dengan forbidden" }
          : { ok: false, reason: `ekspektasi forbidden, dapat ${code || resp.status}` };
      },
    },
    {
      name: "guest-call-open-tool",
      run: async () => {
        const { token, rid } = mintToken(keysCtx, { ...baseOpts, kind: "guest" });
        const resp = await sendRpc({
          url: args.url,
          token,
          method: "tools/call",
          params: { name: "big_result", arguments: { bytes: 16 }, _meta: { requestId: rid } },
          requestId: rid,
        });
        if (resp.body?.error || !extractToolText(resp)) {
          return { ok: false, reason: `gagal big_result: ${getErrorCode(resp) || resp.status}` };
        }
        return { ok: true, reason: "tool publik mengembalikan hasil untuk tamu" };
      },
    },
  ];

  let passed = 0;
  let failed = 0;

  for (const testCase of cases) {
    try {
      const outcome = await testCase.run();
      if (outcome.ok) {
        passed += 1;
        console.log(`PASS ${testCase.name} - ${outcome.reason}`);
      } else {
        failed += 1;
        console.log(`FAIL ${testCase.name} - ${outcome.reason}`);
      }
    } catch (err) {
      if (err instanceof UnreachableServerError) {
        console.error(err.message);
        process.exit(2);
      }
      failed += 1;
      console.log(`FAIL ${testCase.name} - ${err.message}`);
    }
  }

  console.log(`Ringkasan: ${passed}/${cases.length} lulus, ${failed} gagal`);
  process.exit(failed > 0 ? 1 : 0);
}

main();
