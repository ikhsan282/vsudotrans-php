'use strict';

/**
 * Loopback-only OpenAI-compatible HTTP bridge for Antigravity CLI (`agy`).
 * Enables VSudoTrans PHP (Apache/PHP-FPM) to call Antigravity DirectSDK models
 * via standard /v1/chat/completions with SSE streaming & JSON failover support.
 */
const http = require('http');
const fs = require('fs');
const os = require('os');
const path = require('path');
const crypto = require('crypto');
const { spawn } = require('child_process');

function loadEnvFile(envPath) {
  try {
    if (!fs.existsSync(envPath)) return;
    const raw = fs.readFileSync(envPath, 'utf8');
    for (const rawLine of raw.split(/\r?\n/)) {
      const line = rawLine.trim();
      if (!line || line.startsWith('#') || !line.includes('=')) continue;
      const idx = line.indexOf('=');
      const k = line.slice(0, idx).trim();
      let v = line.slice(idx + 1).trim();
      if ((v.startsWith('"') && v.endsWith('"')) || (v.startsWith("'") && v.endsWith("'"))) {
        v = v.slice(1, -1);
      }
      if (k && process.env[k] === undefined) {
        process.env[k] = v;
      }
    }
  } catch (err) {
    console.error('[agy-bridge] Failed loading .env:', err.message);
  }
}

loadEnvFile(path.resolve(__dirname, '..', '.env'));

const HOST = '127.0.0.1';
const PORT = Math.max(1, parseInt(process.env.AGY_BRIDGE_PORT || '3010', 10) || 3010);
const MAX_CONCURRENCY = Math.max(1, parseInt(process.env.AGY_BRIDGE_MAX_CONCURRENCY || '3', 10) || 3);
const DEFAULT_MODEL = (process.env.VSUDO_AI_PRIMARY_MODEL || 'gemini-4-hydrogen-medium').trim();
const EMPTY_WORKSPACE = path.join(os.tmpdir(), 'vsudotrans-agy-workspace');

try {
  fs.mkdirSync(EMPTY_WORKSPACE, { recursive: true });
} catch (_) {}

function resolveAgyBinary() {
  const candidates = [
    process.env.AGY_BIN,
    path.join(os.homedir(), '.local', 'bin', 'agy'),
    path.join(os.homedir(), 'AppData', 'Local', 'agy', 'bin', 'agy.exe'),
  ].filter(Boolean);

  for (const cand of candidates) {
    try {
      if (fs.existsSync(cand)) {
        return { bin: cand, found: true };
      }
    } catch (_) {}
  }
  return { bin: process.platform === 'win32' ? 'agy.exe' : 'agy', found: false };
}

function getSecret() {
  return String(process.env.VSUDO_AI_PRIMARY_API_KEY || process.env.AGY_BRIDGE_SECRET || '').trim();
}

function sha256Digest(str) {
  return crypto.createHash('sha256').update(String(str), 'utf8').digest();
}

function isAuthorized(req) {
  const secret = getSecret();
  if (!secret) return { ok: false, status: 503, error: 'Bridge secret not configured' };
  const auth = String(req.headers.authorization || '');
  if (!auth.toLowerCase().startsWith('bearer ')) {
    return { ok: false, status: 401, error: 'Missing bearer token' };
  }
  const token = auth.slice(7).trim();
  if (!token) {
    return { ok: false, status: 401, error: 'Empty bearer token' };
  }
  const match = crypto.timingSafeEqual(sha256Digest(token), sha256Digest(secret));
  return match ? { ok: true } : { ok: false, status: 401, error: 'Invalid bearer token' };
}

function parseModelAndEffort(rawModel) {
  let modelStr = String(rawModel || DEFAULT_MODEL || 'gemini-4-hydrogen-medium').trim();
  let effort = 'medium';
  const m = modelStr.match(/^(.+?)-(low|medium|high|xhigh|max)$/i);
  if (m) {
    modelStr = m[1].trim();
    effort = m[2].toLowerCase();
  }
  if (modelStr.toLowerCase() === 'hydrogen') {
    modelStr = 'gemini-4-hydrogen';
  }
  return { baseModel: modelStr, effort };
}

function buildPromptFromMessages(messages, responseFormat) {
  const parts = [];
  if (Array.isArray(messages)) {
    for (const msg of messages) {
      if (!msg || typeof msg !== 'object') continue;
      const role = String(msg.role || 'user').toUpperCase();
      let content = '';
      if (typeof msg.content === 'string') {
        content = msg.content;
      } else if (Array.isArray(msg.content)) {
        content = msg.content
          .map((p) => (p && typeof p === 'object' && p.type === 'text' ? String(p.text || '') : ''))
          .filter(Boolean)
          .join('\n');
      }
      if (content.trim() !== '') {
        parts.push(`[${role}]\n${content.trim()}`);
      }
    }
  }
  if (responseFormat && responseFormat.type === 'json_object') {
    parts.push('[FORMAT INSTRUCTION]\nReply with ONLY one valid JSON object. Do not wrap in markdown fences or add extra commentary.');
  }
  return parts.join('\n\n');
}

function sendJson(res, status, obj) {
  if (res.writableEnded) return;
  const body = JSON.stringify(obj);
  res.writeHead(status, {
    'Content-Type': 'application/json; charset=utf-8',
    'Cache-Control': 'no-store',
  });
  res.end(body);
}

let activeRequests = 0;

function handleChatCompletions(req, res) {
  const auth = isAuthorized(req);
  if (!auth.ok) {
    return sendJson(res, auth.status, { error: { message: auth.error, type: 'auth_error' } });
  }
  if (activeRequests >= MAX_CONCURRENCY) {
    return sendJson(res, 503, { error: { message: 'BUSY: concurrent request limit reached', type: 'bridge_busy' } });
  }

  let rawBody = '';
  let bodyTooLarge = false;
  req.on('data', (chunk) => {
    rawBody += chunk;
    if (rawBody.length > 2 * 1024 * 1024) {
      bodyTooLarge = true;
      req.destroy();
    }
  });

  req.on('end', () => {
    if (bodyTooLarge) {
      return sendJson(res, 413, { error: { message: 'Payload too large', type: 'invalid_request' } });
    }
    let payload;
    try {
      payload = JSON.parse(rawBody || '{}');
    } catch (_) {
      return sendJson(res, 400, { error: { message: 'Invalid JSON body', type: 'invalid_request' } });
    }

    const prompt = buildPromptFromMessages(payload.messages, payload.response_format);
    if (!prompt) {
      return sendJson(res, 400, { error: { message: 'Empty messages payload', type: 'invalid_request' } });
    }

    const requestedModel = String(payload.model || DEFAULT_MODEL).trim();
    const { baseModel, effort } = parseModelAndEffort(requestedModel);
    const isStream = Boolean(payload.stream);
    const { bin: agyBin } = resolveAgyBinary();

    activeRequests++;
    let released = false;
    const release = () => {
      if (!released) {
        released = true;
        activeRequests = Math.max(0, activeRequests - 1);
      }
    };

    const reqId = 'chatcmpl-agy-' + crypto.randomBytes(6).toString('hex');
    const created = Math.floor(Date.now() / 1000);
    const args = [
      '-p', prompt,
      '--model', baseModel,
      '--effort', effort,
      '--output-format', 'stream-json',
      '--disable-slash-commands',
      '--print-timeout', '45s',
    ];

    let child;
    try {
      child = spawn(agyBin, args, {
        cwd: EMPTY_WORKSPACE,
        stdio: ['ignore', 'pipe', 'pipe'],
      });
    } catch (err) {
      release();
      return sendJson(res, 503, { error: { message: 'Failed to launch agy: ' + err.message, type: 'bridge_unavailable' } });
    }

    let stdoutBuf = '';
    let stderrBuf = '';
    let emittedText = '';
    let headersSent = false;
    let roleSent = false;
    let resultError = '';
    let spawnErr = '';

    function emitSseDelta(delta) {
      if (!delta) return;
      if (!headersSent) {
        headersSent = true;
        res.writeHead(200, {
          'Content-Type': 'text/event-stream; charset=utf-8',
          'Cache-Control': 'no-cache',
          'Connection': 'keep-alive',
        });
      }
      const deltaObj = roleSent ? { content: delta } : { role: 'assistant', content: delta };
      roleSent = true;
      const frame = {
        id: reqId,
        object: 'chat.completion.chunk',
        created,
        model: requestedModel,
        choices: [{ index: 0, delta: deltaObj, finish_reason: null }],
      };
      res.write('data: ' + JSON.stringify(frame) + '\n\n');
    }

    function processNdjsonLine(line) {
      const trimmed = line.trim();
      if (!trimmed) return;
      let evt;
      try {
        evt = JSON.parse(trimmed);
      } catch (_) {
        return;
      }
      if (evt.event === 'step_update' && evt.step_update && evt.step_update.step_type === 'agent_response') {
        const delta = evt.step_update.text_delta;
        if (typeof delta === 'string' && delta !== '') {
          emittedText += delta;
          if (isStream) emitSseDelta(delta);
        }
      } else if (evt.event === 'result' && evt.result) {
        if (evt.result.status && evt.result.status !== 'SUCCESS') {
          resultError = String(evt.result.error || evt.result.status);
        } else if (typeof evt.result.response === 'string' && evt.result.response !== '' && !emittedText) {
          emittedText = evt.result.response;
          if (isStream) emitSseDelta(emittedText);
        }
      }
    }

    child.stdout.on('data', (chunk) => {
      stdoutBuf += chunk.toString('utf8');
      let nl;
      while ((nl = stdoutBuf.indexOf('\n')) !== -1) {
        const line = stdoutBuf.slice(0, nl);
        stdoutBuf = stdoutBuf.slice(nl + 1);
        processNdjsonLine(line);
      }
    });

    child.stderr.on('data', (chunk) => {
      if (stderrBuf.length < 4096) {
        stderrBuf += chunk.toString('utf8');
      }
      if (!headersSent && !resultError && /authentication required|waiting for authentication/i.test(stderrBuf)) {
        resultError = 'agy authentication required';
        if (child && !child.killed) {
          try { child.kill('SIGKILL'); } catch (_) {}
        }
        release();
        sendJson(res, 503, { error: { message: resultError, type: 'bridge_unavailable' } });
      }
    });

    child.on('error', (err) => {
      spawnErr = err.message || 'spawn error';
    });

    res.on('close', () => {
      if (!res.writableFinished && child && !child.killed) {
        try { child.kill('SIGTERM'); } catch (_) {}
        setTimeout(() => {
          try { if (!child.killed) child.kill('SIGKILL'); } catch (_) {}
        }, 2000).unref();
      }
      release();
    });

    child.on('close', (code) => {
      if (stdoutBuf.trim()) {
        processNdjsonLine(stdoutBuf);
        stdoutBuf = '';
      }
      release();

      if (res.writableEnded) return;

      if (!headersSent) {
        if (spawnErr || resultError || code !== 0 || !emittedText.trim()) {
          const msg = resultError || spawnErr || stderrBuf.trim() || `agy exited with code ${code}`;
          return sendJson(res, 503, { error: { message: msg, type: 'bridge_unavailable' } });
        }
        if (isStream) {
          emitSseDelta(emittedText);
          res.write('data: ' + JSON.stringify({
            id: reqId,
            object: 'chat.completion.chunk',
            created,
            model: requestedModel,
            choices: [{ index: 0, delta: {}, finish_reason: 'stop' }],
          }) + '\n\n');
          res.write('data: [DONE]\n\n');
          return res.end();
        }
        return sendJson(res, 200, {
          id: reqId,
          object: 'chat.completion',
          created,
          model: requestedModel,
          choices: [{
            index: 0,
            message: { role: 'assistant', content: emittedText.trim() },
            finish_reason: 'stop',
          }],
        });
      }

      res.write('data: ' + JSON.stringify({
        id: reqId,
        object: 'chat.completion.chunk',
        created,
        model: requestedModel,
        choices: [{ index: 0, delta: {}, finish_reason: 'stop' }],
      }) + '\n\n');
      res.write('data: [DONE]\n\n');
      res.end();
    });
  });
}

const server = http.createServer((req, res) => {
  const urlPath = (req.url || '/').split('?')[0];
  if (req.method === 'GET' && urlPath === '/health') {
    const agy = resolveAgyBinary();
    return sendJson(res, 200, {
      ok: true,
      agy_bin: agy.bin,
      agy_found: agy.found,
      active_requests: activeRequests,
      max_concurrency: MAX_CONCURRENCY,
      default_model: DEFAULT_MODEL,
    });
  }
  if (req.method === 'GET' && urlPath === '/v1/models') {
    const auth = isAuthorized(req);
    if (!auth.ok) {
      return sendJson(res, auth.status, { error: { message: auth.error, type: 'auth_error' } });
    }
    return sendJson(res, 200, {
      object: 'list',
      data: ['gemini-4-hydrogen-medium', 'gemini-4-hydrogen-low', 'gemini-4-hydrogen-high'].map((id) => ({
        id,
        object: 'model',
        created: 0,
        owned_by: 'antigravity-directsdk',
      })),
    });
  }
  if (req.method === 'POST' && urlPath === '/v1/chat/completions') {
    return handleChatCompletions(req, res);
  }
  return sendJson(res, 404, { error: { message: 'Not found', type: 'not_found' } });
});

server.listen(PORT, HOST, () => {
  const agy = resolveAgyBinary();
  console.log(`[agy-bridge] Listening on http://${HOST}:${PORT} (agy=${agy.bin}, found=${agy.found})`);
});
