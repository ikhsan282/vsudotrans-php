import 'dotenv/config';
import crypto from 'node:crypto';
import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import express from 'express';
import pino from 'pino';
import QRCode from 'qrcode';
import sharp from 'sharp';
import { WebSocketServer } from 'ws';
import makeWASocket, {
  DEFAULT_CONNECTION_CONFIG,
  DisconnectReason,
  downloadMediaMessage,
  fetchLatestBaileysVersion,
  fetchLatestWaWebVersion,
  makeCacheableSignalKeyStore,
  proto,
  useMultiFileAuthState,
} from '@whiskeysockets/baileys';
import {
  compute405BackoffMs,
  createWaVersionManager,
  formatWaVersion,
} from './wa_version.js';

const HOST = process.env.HOST || '127.0.0.1';
const PORT = Number(process.env.PORT || 3005);
const SECRET = String(process.env.WA_GATEWAY_SECRET || '').trim();
const WEBHOOK_URL = String(process.env.WA_WEBHOOK_URL || 'http://127.0.0.1:8080/vsudotrans-php/api/wa/webhook.php').trim();
const AUTH_DIR = path.resolve(process.env.AUTH_DIR || './auth');
const MAX_MEDIA_BYTES = Math.max(1, Number(process.env.MAX_MEDIA_MB || 15)) * 1024 * 1024;
const LOG_LEVEL = process.env.LOG_LEVEL || 'warn';
const SYNC_FULL_HISTORY = String(process.env.WA_SYNC_FULL_HISTORY || 'true').trim().toLowerCase() !== 'false';
const HISTORY_SYNC_DAYS = Math.max(0, Number(process.env.WA_HISTORY_SYNC_DAYS ?? 90));
const HISTORY_MAX_PER_CHAT = Math.max(5, Number(process.env.WA_HISTORY_MAX_PER_CHAT ?? 80));
const HISTORY_MAX_TOTAL = Math.max(50, Number(process.env.WA_HISTORY_MAX_TOTAL ?? 3000));
const HISTORY_BATCH_SIZE = 80;
const VERSION_CACHE_TTL_MS = Math.max(5, Number(process.env.WA_VERSION_CACHE_MINUTES || 120)) * 60 * 1000;
const STARTUP_STAGGER_MS = Math.max(0, Number(process.env.WA_STARTUP_STAGGER_MS ?? 2000));
let shuttingDown = false;

const __dirname = path.dirname(fileURLToPath(import.meta.url));
let BAILEYS_PKG_VERSION = 'unknown';
try {
  const bPkg = JSON.parse(
    fs.readFileSync(path.join(__dirname, 'node_modules', '@whiskeysockets', 'baileys', 'package.json'), 'utf8')
  );
  if (bPkg?.version) BAILEYS_PKG_VERSION = String(bPkg.version);
} catch {}

fs.mkdirSync(AUTH_DIR, { recursive: true });

if (!SECRET) {
  console.warn('[wa-gateway] PERINGATAN: WA_GATEWAY_SECRET kosong di .env — set secret yang sama dengan PHP di production!');
}

const logger = pino({ level: LOG_LEVEL });
const sessions = new Map();       // session_key -> state object
const groupCache = new Map();     // `${sessionKey}:${jid}` -> { subject, ts }
const groupParticipantsCache = new Map(); // `${sessionKey}:${jid}` -> { subject, participants, ts }
const wsClients = new Set();      // Set<{ ws, cid, keys: Set<string> }>
const waVersionManager = createWaVersionManager({
  envVersion: process.env.WA_WEB_VERSION,
  ttlMs: VERSION_CACHE_TTL_MS,
  fetchLatestWaWebVersionFn: fetchLatestWaWebVersion,
  fetchLatestBaileysVersionFn: fetchLatestBaileysVersion,
  bundledVersion: DEFAULT_CONNECTION_CONFIG?.version,
  logFn: (lvl, msg) => {
    if (lvl === 'warn') console.warn(`[wa-gateway] ${msg}`);
    else if (lvl === 'info') console.log(`[wa-gateway] ${msg}`);
  },
});

function sleep(ms) {
  return new Promise((r) => setTimeout(r, ms));
}

function hmacSign(rawBody, ts) {
  if (!SECRET) return '';
  return crypto.createHmac('sha256', SECRET).update(`${ts}\n${rawBody}`).digest('hex');
}

function safeEqualHex(a, b) {
  if (!a || !b || a.length !== b.length) return false;
  try {
    return crypto.timingSafeEqual(Buffer.from(a, 'utf8'), Buffer.from(b, 'utf8'));
  } catch {
    return false;
  }
}

function verifyHmacReq(req, res, next) {
  if (!SECRET) return next();
  const ts = String(req.headers['x-wa-timestamp'] || '').trim();
  const sig = String(req.headers['x-wa-signature'] || '').trim().toLowerCase();
  if (!ts || !sig || !/^\d+$/.test(ts)) {
    return res.status(401).json({ ok: false, error: 'Missing HMAC headers' });
  }
  const now = Math.floor(Date.now() / 1000);
  if (Math.abs(now - Number(ts)) > 300) {
    return res.status(401).json({ ok: false, error: 'HMAC timestamp expired' });
  }
  const raw = req.rawBody || '';
  const expected = hmacSign(raw, ts);
  if (!safeEqualHex(expected, sig)) {
    return res.status(401).json({ ok: false, error: 'Invalid HMAC signature' });
  }
  return next();
}

function verifyWsToken(token) {
  const parts = String(token || '').split('.');
  if (parts.length !== 2) return null;
  const [b64, sig] = parts;
  if (SECRET) {
    const expected = crypto.createHmac('sha256', SECRET).update(b64).digest('hex');
    if (!safeEqualHex(expected, sig.toLowerCase())) return null;
  }
  try {
    const b64Std = b64.replace(/-/g, '+').replace(/_/g, '/') + '==='.slice((b64.length + 3) % 4);
    const payload = JSON.parse(Buffer.from(b64Std, 'base64').toString('utf8'));
    if (!payload || Number(payload.exp || 0) < Math.floor(Date.now() / 1000)) {
      return null;
    }
    return {
      cid: payload.cid ?? null,
      keys: new Set(Array.isArray(payload.keys) ? payload.keys.map(String) : []),
    };
  } catch {
    return null;
  }
}

function broadcastWs(sessionKey, payload) {
  if (wsClients.size === 0) return;
  const msgStr = JSON.stringify(payload);
  for (const c of wsClients) {
    if (c.ws.readyState !== 1) continue;
    if (c.keys.has(sessionKey)) {
      try {
        c.ws.send(msgStr);
      } catch {}
    }
  }
}

async function postWebhook(payload) {
  const rawBody = JSON.stringify(payload);
  for (let attempt = 0; attempt < 3; attempt++) {
    try {
      const ts = String(Math.floor(Date.now() / 1000));
      const headers = { 'Content-Type': 'application/json', 'X-Wa-Timestamp': ts };
      if (SECRET) {
        headers['X-Wa-Signature'] = hmacSign(rawBody, ts);
      }
      const resp = await fetch(WEBHOOK_URL, {
        method: 'POST',
        headers,
        body: rawBody,
        signal: AbortSignal.timeout(15000),
      });
      if (resp.ok) {
        return true;
      }
    } catch (err) {
      if (attempt === 2) {
        logger.error({ err: String(err), event: payload.event }, 'Webhook delivery failed after 3 attempts');
      }
    }
    await sleep(600 * (attempt + 1));
  }
  return false;
}

function hasSavedCreds(sessionKey) {
  const cleanKey = String(sessionKey || '').replace(/[^a-zA-Z0-9_-]/g, '');
  if (!cleanKey) return false;
  return fs.existsSync(path.join(AUTH_DIR, cleanKey, 'creds.json'));
}

function parseMsgTimestamp(rawTs) {
  if (rawTs === null || rawTs === undefined) return 0;
  let n = 0;
  if (typeof rawTs === 'number') {
    n = rawTs;
  } else if (typeof rawTs === 'bigint') {
    n = Number(rawTs);
  } else if (typeof rawTs === 'object') {
    if (typeof rawTs.toNumber === 'function') n = Number(rawTs.toNumber());
    else if (rawTs.low !== undefined) n = Number(rawTs.low);
    else n = Number(rawTs);
  } else {
    n = Number(rawTs);
  }
  return Number.isFinite(n) && n > 0 ? Math.floor(n) : 0;
}

function getOrInitState(sessionKey) {
  const cleanKey = String(sessionKey || '').replace(/[^a-zA-Z0-9_-]/g, '');
  if (!cleanKey) throw new Error('session_key tidak valid');
  if (!sessions.has(cleanKey)) {
    sessions.set(cleanKey, {
      sessionKey: cleanKey,
      sock: null,
      status: 'disconnected',
      qrCode: null,
      pairingCode: null,
      phoneNumber: null,
      lastError: null,
      reconnectAttempts: 0,
      consecutive405: 0,
      lastUsedWaVersion: null,
      reconnectTimer: null,
      closing: false,
      queue: Promise.resolve(),
      lastSentAt: 0,
      msgStore: new Map(),
      msgStoreLoaded: false,
      msgStoreSaveTimer: null,
      historySyncedCount: 0,
      lastHistorySyncAt: null,
      contactNames: new Map(),
      lidToPn: new Map(),
      lidCacheLoaded: false,
      lidCacheSaveTimer: null,
      pendingLidSync: new Map(),
      lidSyncTimer: null,
    });
  }
  return sessions.get(cleanKey);
}

const MSG_STORE_MAX_MEM = 1000;
const MSG_STORE_MAX_DISK = 500;

function msgCachePath(sessionKey) {
  return path.join(AUTH_DIR, sessionKey, '_sent_cache.json');
}

function loadMsgStore(state) {
  if (state.msgStoreLoaded) return;
  state.msgStoreLoaded = true;
  const fp = msgCachePath(state.sessionKey);
  try {
    if (!fs.existsSync(fp)) return;
    const raw = fs.readFileSync(fp, 'utf8');
    const entries = JSON.parse(raw);
    if (!Array.isArray(entries)) return;
    for (const item of entries) {
      if (!Array.isArray(item) || item.length < 2) continue;
      const [id, b64] = item;
      const cleanId = String(id || '').trim();
      if (!cleanId || typeof b64 !== 'string' || !b64) continue;
      try {
        const decoded = proto.Message.decode(Buffer.from(b64, 'base64'));
        if (decoded) {
          if (state.msgStore.size >= MSG_STORE_MAX_MEM) {
            const oldestKey = state.msgStore.keys().next().value;
            if (oldestKey !== undefined) state.msgStore.delete(oldestKey);
          }
          state.msgStore.set(cleanId, decoded);
        }
      } catch {}
    }
  } catch (err) {
    logger.warn({ err: String(err), session: state.sessionKey }, 'Failed to load _sent_cache.json');
  }
}

function scheduleSaveMsgStore(state) {
  if (state.msgStoreSaveTimer) return;
  state.msgStoreSaveTimer = setTimeout(() => {
    state.msgStoreSaveTimer = null;
    try {
      const sessionDir = path.join(AUTH_DIR, state.sessionKey);
      fs.mkdirSync(sessionDir, { recursive: true });
      const entries = Array.from(state.msgStore.entries()).slice(-MSG_STORE_MAX_DISK);
      const serialized = [];
      for (const [id, msg] of entries) {
        try {
          const buf = proto.Message.encode(proto.Message.fromObject(msg)).finish();
          serialized.push([id, Buffer.from(buf).toString('base64')]);
        } catch {}
      }
      const fp = msgCachePath(state.sessionKey);
      const tmpFp = `${fp}.tmp`;
      fs.writeFileSync(tmpFp, JSON.stringify(serialized), 'utf8');
      fs.renameSync(tmpFp, fp);
    } catch (err) {
      logger.warn({ err: String(err), session: state.sessionKey }, 'Failed to save _sent_cache.json');
    }
  }, 1000);
}

function rememberMessage(state, key, message) {
  const id = String(key?.id || '').trim();
  if (!id || !message) return;
  if (state.msgStore.has(id)) {
    state.msgStore.delete(id);
  } else if (state.msgStore.size >= MSG_STORE_MAX_MEM) {
    const oldestKey = state.msgStore.keys().next().value;
    if (oldestKey !== undefined) state.msgStore.delete(oldestKey);
  }
  state.msgStore.set(id, message);
  scheduleSaveMsgStore(state);
}

function lookupMessage(state, key) {
  const id = String(key?.id || '').trim();
  if (!id) return undefined;
  return state.msgStore.get(id);
}

async function getGroupSubject(state, remoteJid) {
  const cacheKey = `${state.sessionKey}:${remoteJid}`;
  const cached = groupCache.get(cacheKey);
  if (cached && Date.now() - cached.ts < 30 * 60 * 1000) {
    return cached.subject;
  }
  try {
    if (!state.sock) return '';
    const meta = await state.sock.groupMetadata(remoteJid);
    const subject = String(meta?.subject || '').trim();
    if (subject) {
      groupCache.set(cacheKey, { subject, ts: Date.now() });
    }
    return subject;
  } catch {
    return cached?.subject || '';
  }
}

function unwrapMessage(m) {
  if (!m) return null;
  if (m.ephemeralMessage?.message) return unwrapMessage(m.ephemeralMessage.message);
  if (m.viewOnceMessage?.message) return unwrapMessage(m.viewOnceMessage.message);
  if (m.viewOnceMessageV2?.message) return unwrapMessage(m.viewOnceMessageV2.message);
  if (m.editedMessage?.message?.protocolMessage?.editedMessage) {
    return unwrapMessage(m.editedMessage.message.protocolMessage.editedMessage);
  }
  return m;
}

function normalizeJidUser(jid) {
  return String(jid || '').trim().replace(/:\d+@/, '@');
}

const LID_CACHE_MAX = 5000;

function lidCachePath(sessionKey) {
  return path.join(AUTH_DIR, sessionKey, '_lid_cache.json');
}

function loadLidCache(state) {
  if (state.lidCacheLoaded) return;
  state.lidCacheLoaded = true;
  try {
    const fp = lidCachePath(state.sessionKey);
    if (!fs.existsSync(fp)) return;
    const parsed = JSON.parse(fs.readFileSync(fp, 'utf8'));
    if (Array.isArray(parsed?.lidToPn)) {
      for (const pair of parsed.lidToPn) {
        if (!Array.isArray(pair) || pair.length < 2) continue;
        const l = normalizeJidUser(pair[0]);
        const p = normalizeJidUser(pair[1]);
        if (l.endsWith('@lid') && p.endsWith('@s.whatsapp.net')) {
          state.lidToPn.set(l, p);
        }
      }
    }
    if (Array.isArray(parsed?.contactNames)) {
      for (const pair of parsed.contactNames) {
        if (!Array.isArray(pair) || pair.length < 2) continue;
        const j = normalizeJidUser(pair[0]);
        const nm = String(pair[1] || '').trim();
        if (j && nm) state.contactNames.set(j, nm);
      }
    }
  } catch (err) {
    logger.warn({ err: String(err), session: state.sessionKey }, 'Failed to load _lid_cache.json');
  }
}

function scheduleSaveLidCache(state) {
  if (state.lidCacheSaveTimer) return;
  state.lidCacheSaveTimer = setTimeout(() => {
    state.lidCacheSaveTimer = null;
    try {
      const dir = path.join(AUTH_DIR, state.sessionKey);
      fs.mkdirSync(dir, { recursive: true });
      const payload = {
        lidToPn: Array.from(state.lidToPn.entries()).slice(-LID_CACHE_MAX),
        contactNames: Array.from(state.contactNames.entries()).slice(-LID_CACHE_MAX),
      };
      const fp = lidCachePath(state.sessionKey);
      const tmp = `${fp}.tmp`;
      fs.writeFileSync(tmp, JSON.stringify(payload), 'utf8');
      fs.renameSync(tmp, fp);
    } catch (err) {
      logger.warn({ err: String(err), session: state.sessionKey }, 'Failed to save _lid_cache.json');
    }
  }, 2000);
  if (typeof state.lidCacheSaveTimer.unref === 'function') state.lidCacheSaveTimer.unref();
}

function scheduleFlushLidSync(state) {
  if (state.lidSyncTimer) return;
  state.lidSyncTimer = setTimeout(async () => {
    state.lidSyncTimer = null;
    if (!state.pendingLidSync || state.pendingLidSync.size === 0) return;
    const allItems = Array.from(state.pendingLidSync.values());
    state.pendingLidSync.clear();
    for (let i = 0; i < allItems.length; i += 100) {
      const chunk = allItems.slice(i, i + 100);
      await postWebhook({
        event: 'lid_sync',
        session_key: state.sessionKey,
        items: chunk,
      }).catch(() => {});
    }
  }, 2500);
  if (typeof state.lidSyncTimer.unref === 'function') state.lidSyncTimer.unref();
}

function isUsefulContactName(name) {
  const s = String(name || '').trim();
  if (!s || s.endsWith('@lid') || s.endsWith('@s.whatsapp.net') || s.endsWith('@g.us')) return false;
  if (/^\+?\d{7,}$/.test(s)) return false;
  return true;
}

function recordLidMapping(state, rawLid, rawPn, rawName) {
  const lid = normalizeJidUser(rawLid);
  const pn = normalizeJidUser(rawPn);
  const nm = isUsefulContactName(rawName) ? String(rawName).trim().slice(0, 160) : '';
  let changed = false;

  if (lid.endsWith('@lid') && pn.endsWith('@s.whatsapp.net')) {
    if (state.lidToPn.get(lid) !== pn) {
      state.lidToPn.set(lid, pn);
      changed = true;
    }
  }
  if (nm) {
    if (lid.endsWith('@lid') && state.contactNames.get(lid) !== nm) {
      state.contactNames.set(lid, nm);
      changed = true;
    }
    if (pn.endsWith('@s.whatsapp.net') && state.contactNames.get(pn) !== nm) {
      state.contactNames.set(pn, nm);
      changed = true;
    }
  }
  if (lid.endsWith('@lid') && (pn.endsWith('@s.whatsapp.net') || nm)) {
    const prev = state.pendingLidSync.get(lid) || { lid_jid: lid, phone_jid: '', name: '' };
    const nextPn = pn.endsWith('@s.whatsapp.net') ? pn : prev.phone_jid;
    const nextNm = nm || prev.name || (nextPn ? (state.contactNames.get(nextPn) || '') : '') || state.contactNames.get(lid) || '';
    state.pendingLidSync.set(lid, { lid_jid: lid, phone_jid: nextPn, name: nextNm });
    scheduleFlushLidSync(state);
  }
  if (changed) {
    scheduleSaveLidCache(state);
  }
}

function sanitizeMentionJids(raw) {
  const arr = Array.isArray(raw) ? raw : [];
  const seen = new Set();
  const out = [];
  for (const item of arr) {
    const jid = normalizeJidUser(item);
    if (!jid || seen.has(jid)) continue;
    if (!/^[^@\s]{3,80}@(s\.whatsapp\.net|lid)$/.test(jid)) continue;
    seen.add(jid);
    out.push(jid);
    if (out.length >= 100) break;
  }
  return out;
}

function isUsableQuotedMessage(m) {
  const um = unwrapMessage(m);
  if (!um || typeof um !== 'object') return false;
  return Boolean(
    typeof um.conversation === 'string'
    || um.extendedTextMessage
    || um.imageMessage
    || um.videoMessage
    || um.documentMessage
    || um.documentWithCaptionMessage?.message?.documentMessage
    || um.audioMessage
    || um.stickerMessage
    || um.locationMessage
  );
}

function extractMessageDetails(rawMsg) {
  const msg = unwrapMessage(rawMsg.message);
  if (!msg) return null;
  if (msg.protocolMessage && !msg.protocolMessage.editedMessage) return null;
  if (msg.senderKeyDistributionMessage && Object.keys(msg).length === 1) return null;

  let msgType = 'text';
  let body = '';
  let mediaMime = '';
  let mediaName = '';
  let contextInfo = null;
  let hasDownloadableMedia = false;

  if (typeof msg.conversation === 'string') {
    body = msg.conversation;
  } else if (msg.extendedTextMessage) {
    body = msg.extendedTextMessage.text || '';
    contextInfo = msg.extendedTextMessage.contextInfo;
  } else if (msg.imageMessage) {
    msgType = 'image';
    body = msg.imageMessage.caption || '';
    mediaMime = msg.imageMessage.mimetype || 'image/jpeg';
    contextInfo = msg.imageMessage.contextInfo;
    hasDownloadableMedia = true;
  } else if (msg.documentMessage || msg.documentWithCaptionMessage?.message?.documentMessage) {
    const doc = msg.documentMessage || msg.documentWithCaptionMessage.message.documentMessage;
    msgType = 'document';
    body = doc.caption || '';
    mediaMime = doc.mimetype || 'application/pdf';
    mediaName = doc.fileName || 'dokumen';
    contextInfo = doc.contextInfo;
    hasDownloadableMedia = true;
  } else if (msg.audioMessage) {
    msgType = 'audio';
    mediaMime = msg.audioMessage.mimetype || 'audio/ogg';
    contextInfo = msg.audioMessage.contextInfo;
    hasDownloadableMedia = true;
  } else if (msg.videoMessage) {
    msgType = 'video';
    body = msg.videoMessage.caption || '';
    mediaMime = msg.videoMessage.mimetype || 'video/mp4';
    contextInfo = msg.videoMessage.contextInfo;
    hasDownloadableMedia = true;
  } else if (msg.stickerMessage) {
    msgType = 'sticker';
    mediaMime = msg.stickerMessage.mimetype || 'image/webp';
    contextInfo = msg.stickerMessage.contextInfo;
    hasDownloadableMedia = true;
  } else if (msg.locationMessage) {
    msgType = 'location';
    const lat = msg.locationMessage.degreesLatitude;
    const lng = msg.locationMessage.degreesLongitude;
    const nm = msg.locationMessage.name || msg.locationMessage.address || '';
    body = `${nm ? nm + ' — ' : ''}https://maps.google.com/?q=${lat},${lng}`;
  } else if (msg.buttonsResponseMessage) {
    body = msg.buttonsResponseMessage.selectedDisplayText || msg.buttonsResponseMessage.selectedButtonId || '';
  } else if (msg.listResponseMessage) {
    body = msg.listResponseMessage.title || '';
  } else if (msg.templateButtonReplyMessage) {
    body = msg.templateButtonReplyMessage.selectedDisplayText || '';
  } else {
    return null;
  }

  let quotedWaMsgId = '';
  let quotedBody = '';
  if (contextInfo?.stanzaId) {
    quotedWaMsgId = String(contextInfo.stanzaId);
    const qm = unwrapMessage(contextInfo.quotedMessage);
    if (qm) {
      if (typeof qm.conversation === 'string' && qm.conversation) {
        quotedBody = qm.conversation;
      } else if (qm.extendedTextMessage?.text) {
        quotedBody = qm.extendedTextMessage.text;
      } else if (qm.imageMessage) {
        quotedBody = qm.imageMessage.caption || '[Foto]';
      } else if (qm.videoMessage) {
        quotedBody = qm.videoMessage.caption || '[Video]';
      } else if (qm.documentMessage || qm.documentWithCaptionMessage?.message?.documentMessage) {
        const qdoc = qm.documentMessage || qm.documentWithCaptionMessage.message.documentMessage;
        quotedBody = qdoc.caption || (qdoc.fileName ? `[Dokumen] ${qdoc.fileName}` : '[Dokumen]');
      } else if (qm.audioMessage) {
        quotedBody = '[Pesan Suara]';
      } else if (qm.stickerMessage) {
        quotedBody = '[Stiker]';
      } else if (qm.locationMessage) {
        const qLoc = qm.locationMessage.name || qm.locationMessage.address || '';
        quotedBody = `[Lokasi]${qLoc ? ` ${qLoc}` : ''}`;
      }
    }
  }

  return {
    msgType,
    body,
    mediaMime,
    mediaName,
    quotedWaMsgId,
    quotedBody,
    hasDownloadableMedia,
  };
}

async function startSession(sessionKey, opts = {}) {
  const state = getOrInitState(sessionKey);
  if (state.reconnectTimer) {
    clearTimeout(state.reconnectTimer);
    state.reconnectTimer = null;
  }
  if (state.sock) {
    try {
      state.closing = true;
      state.sock.end(undefined);
    } catch {}
    state.sock = null;
  }
  state.closing = false;
  state.status = 'connecting';
  state.lastError = null;

  const sessionAuthPath = path.join(AUTH_DIR, state.sessionKey);
  fs.mkdirSync(sessionAuthPath, { recursive: true });
  loadMsgStore(state);
  loadLidCache(state);
  const { state: authState, saveCreds } = await useMultiFileAuthState(sessionAuthPath);
  const verInfo = await waVersionManager.getVersion({ forceRefresh: Boolean(opts.forceVersionRefresh) });
  state.lastUsedWaVersion = verInfo.version || null;

  const retryMap = new Map();
  const msgRetryCounterCache = {
    get(key) { return retryMap.get(key); },
    set(key, val) {
      if (retryMap.size >= 500) {
        const firstKey = retryMap.keys().next().value;
        if (firstKey !== undefined) retryMap.delete(firstKey);
      }
      retryMap.set(key, val);
    },
    del(key) { retryMap.delete(key); },
    flushAll() { retryMap.clear(); },
  };

  const sock = makeWASocket({
    ...(verInfo.version ? { version: verInfo.version } : {}),
    auth: {
      creds: authState.creds,
      keys: makeCacheableSignalKeyStore(authState.keys, logger),
    },
    logger,
    browser: ['VSudoTrans', 'Chrome', '1.0.0'],
    syncFullHistory: SYNC_FULL_HISTORY,
    markOnlineOnConnect: false,
    generateHighQualityLinkPreview: false,
    shouldIgnoreJid: (jid) => !jid || jid === 'status@broadcast' || jid.endsWith('@broadcast') || jid.endsWith('@newsletter'),
    connectTimeoutMs: 30000,
    defaultQueryTimeoutMs: 30000,
    msgRetryCounterCache,
    getMessage: async (key) => {
      const found = lookupMessage(state, key);
      if (found) {
        console.log(`[wa-gateway] retry getMessage HIT session=${state.sessionKey} id=${key?.id || ''} jid=${key?.remoteJid || ''}`);
      } else {
        logger.warn({ session: state.sessionKey, id: key?.id, remoteJid: key?.remoteJid }, 'retry getMessage MISS');
      }
      return found;
    },
  });
  state.sock = sock;

  sock.ev.on('creds.update', saveCreds);

  sock.ev.on('connection.update', async (update) => {
    const { connection, lastDisconnect, qr } = update;

    if (qr) {
      state.status = 'qr';
      state.pairingCode = null;
      try {
        state.qrCode = await QRCode.toDataURL(qr, { margin: 1, width: 300 });
      } catch {
        state.qrCode = null;
      }
      const ev = {
        event: 'connection',
        session_key: state.sessionKey,
        status: 'qr',
        qr_code: state.qrCode,
      };
      broadcastWs(state.sessionKey, ev);
      postWebhook(ev);
    }

    if (connection === 'open') {
      state.status = 'connected';
      state.qrCode = null;
      state.pairingCode = null;
      state.lastError = null;
      state.reconnectAttempts = 0;
      state.consecutive405 = 0;
      state.phoneNumber = sock.user?.id || state.phoneNumber || '';
      const activeVer = formatWaVersion(state.lastUsedWaVersion) || 'unknown';
      console.log(`[wa-gateway] session=${state.sessionKey} connected phone=${state.phoneNumber} wa_version=${activeVer}`);
      const ev = {
        event: 'connection',
        session_key: state.sessionKey,
        status: 'connected',
        phone_number: state.phoneNumber,
      };
      broadcastWs(state.sessionKey, ev);
      postWebhook(ev);

      // Sinkronkan mapping @lid tersimpan + panen participant grup di background
      setTimeout(async () => {
        if (state.closing || state.sock !== sock || state.status !== 'connected') return;
        for (const [lid, pn] of state.lidToPn.entries()) {
          recordLidMapping(state, lid, pn, state.contactNames.get(pn) || state.contactNames.get(lid) || '');
        }
        try {
          if (typeof sock.groupFetchAllParticipating === 'function') {
            const groups = await sock.groupFetchAllParticipating();
            for (const g of Object.values(groups || {})) {
              for (const p of g?.participants || []) {
                const rawId = normalizeJidUser(p?.id || '');
                const rawPn = normalizeJidUser(p?.phoneNumber || p?.pn || (rawId.endsWith('@s.whatsapp.net') ? rawId : ''));
                const rawLid = normalizeJidUser(p?.lid || (rawId.endsWith('@lid') ? rawId : ''));
                const nm = String(p?.name || p?.notify || p?.verifiedName || '').trim();
                if (rawLid) recordLidMapping(state, rawLid, rawPn, nm);
              }
            }
          }
        } catch {}
      }, 4000);
    }

    if (connection === 'close') {
      if (state.closing) return;
      const code = Number(lastDisconnect?.error?.output?.statusCode || 0);
      const isLoggedOut = code === DisconnectReason.loggedOut || code === 401;
      state.sock = null;
      state.status = 'disconnected';
      state.qrCode = null;

      if (isLoggedOut) {
        state.consecutive405 = 0;
        state.lastError = 'Sesi logout dari HP. Silakan scan QR atau Pairing Code ulang.';
        if (state.msgStoreSaveTimer) {
          clearTimeout(state.msgStoreSaveTimer);
          state.msgStoreSaveTimer = null;
        }
        if (state.lidCacheSaveTimer) { clearTimeout(state.lidCacheSaveTimer); state.lidCacheSaveTimer = null; }
        if (state.lidSyncTimer) { clearTimeout(state.lidSyncTimer); state.lidSyncTimer = null; }
        state.msgStore.clear();
        state.msgStoreLoaded = false;
        state.lidToPn.clear();
        state.contactNames.clear();
        state.pendingLidSync.clear();
        state.lidCacheLoaded = false;
        try {
          fs.rmSync(sessionAuthPath, { recursive: true, force: true });
        } catch {}
        const ev = {
          event: 'connection',
          session_key: state.sessionKey,
          status: 'disconnected',
          error: state.lastError,
        };
        broadcastWs(state.sessionKey, ev);
        postWebhook(ev);
        return;
      }

      if (code === DisconnectReason.restartRequired || code === 515) {
        state.lastError = 'Memulai ulang koneksi WhatsApp...';
        const ev = {
          event: 'connection',
          session_key: state.sessionKey,
          status: 'disconnected',
          error: state.lastError,
        };
        broadcastWs(state.sessionKey, ev);
        postWebhook(ev);
        state.reconnectTimer = setTimeout(() => {
          startSession(state.sessionKey).catch((e) => logger.error({ e: String(e) }, 'Restart-required reconnect failed'));
        }, 1500);
        return;
      }

      if (code === 405) {
        state.consecutive405 += 1;
        state.reconnectAttempts += 1;
        waVersionManager.invalidateOn405(state.lastUsedWaVersion);
        const delayMs = compute405BackoffMs(state.consecutive405);
        const usedVer = formatWaVersion(state.lastUsedWaVersion) || 'unknown';
        console.warn(`[wa-gateway] session=${state.sessionKey} close code=405 wa_version=${usedVer} attempt=${state.consecutive405} retry_in_ms=${delayMs}`);
        state.lastError =
          state.consecutive405 <= 3
            ? `Terputus (kode 405, versi ${usedVer}), memperbarui versi WA Web & menyambung ulang...`
            : `Terputus (kode 405, versi ${usedVer} ditolak WA). Klik "Refresh Versi WA" atau update @whiskeysockets/baileys di server.`;
        const ev = {
          event: 'connection',
          session_key: state.sessionKey,
          status: 'disconnected',
          error: state.lastError,
        };
        broadcastWs(state.sessionKey, ev);
        postWebhook(ev);

        state.reconnectTimer = setTimeout(() => {
          startSession(state.sessionKey, { forceVersionRefresh: true }).catch((e) =>
            logger.error({ e: String(e) }, 'Reconnect after 405 failed')
          );
        }, delayMs);
        return;
      }

      state.consecutive405 = 0;
      state.reconnectAttempts += 1;
      const delayMs =
        Math.min(60000, 3000 * Math.pow(2, Math.min(4, state.reconnectAttempts - 1))) +
        Math.floor(Math.random() * 1500);
      state.lastError = `Terputus (kode ${code || 'network'}), mencoba sambung ulang...`;
      const ev = {
        event: 'connection',
        session_key: state.sessionKey,
        status: 'disconnected',
        error: state.lastError,
      };
      broadcastWs(state.sessionKey, ev);
      postWebhook(ev);

      state.reconnectTimer = setTimeout(() => {
        startSession(state.sessionKey).catch((e) => logger.error({ e: String(e) }, 'Reconnect failed'));
      }, delayMs);
    }
  });

  sock.ev.on('groups.update', (updates) => {
    for (const u of updates || []) {
      if (u.id && u.subject) {
        groupCache.set(`${state.sessionKey}:${u.id}`, { subject: u.subject, ts: Date.now() });
        postWebhook({
          event: 'group_subject',
          session_key: state.sessionKey,
          remote_jid: u.id,
          subject: u.subject,
        });
      }
    }
  });

  const handleContactsEvent = (list) => {
    for (const c of list || []) {
      const cId = normalizeJidUser(c?.id || '');
      const cPn = normalizeJidUser(c?.phoneNumber || c?.pn || (cId.endsWith('@s.whatsapp.net') ? cId : ''));
      const cLid = normalizeJidUser(c?.lid || (cId.endsWith('@lid') ? cId : ''));
      const cName = String(c?.name || c?.notify || c?.verifiedName || '').trim();
      if (cLid || cPn) recordLidMapping(state, cLid, cPn, cName);
    }
  };
  const handleChatsEvent = (list) => {
    for (const ch of list || []) {
      const chId = normalizeJidUser(ch?.id || '');
      const chLid = normalizeJidUser(ch?.lidJid || (chId.endsWith('@lid') ? chId : ''));
      const chPn = normalizeJidUser(ch?.pnJid || (chId.endsWith('@s.whatsapp.net') ? chId : ''));
      const chName = String(ch?.name || ch?.subject || '').trim();
      if (chId && !chId.endsWith('@g.us') && (chLid || chPn)) {
        recordLidMapping(state, chLid, chPn, chName);
      }
    }
  };
  sock.ev.on('contacts.upsert', handleContactsEvent);
  sock.ev.on('contacts.update', handleContactsEvent);
  sock.ev.on('chats.upsert', handleChatsEvent);
  sock.ev.on('chats.update', handleChatsEvent);

  sock.ev.on('messaging-history.set', async ({ chats, contacts, messages, isLatest, progress }) => {
    if (!SYNC_FULL_HISTORY) return;
    try {
      const chatSubjectMap = new Map();
      for (const c of contacts || []) {
        const cId = normalizeJidUser(c?.id || '');
        const cPn = normalizeJidUser(c?.phoneNumber || c?.pn || (cId.endsWith('@s.whatsapp.net') ? cId : ''));
        const cLid = normalizeJidUser(c?.lid || (cId.endsWith('@lid') ? cId : ''));
        const cName = String(c?.name || c?.notify || c?.verifiedName || '').trim();
        if (cId && cName) state.contactNames.set(cId, cName);
        if (cLid && cName && !state.contactNames.has(cLid)) state.contactNames.set(cLid, cName);
        if (cLid && cPn) state.lidToPn.set(cLid, cPn);
        if (cLid || cPn) recordLidMapping(state, cLid, cPn, cName);
      }
      for (const ch of chats || []) {
        const chId = normalizeJidUser(ch?.id || '');
        const chName = String(ch?.subject || ch?.name || '').trim();
        if (chId && chName) {
          chatSubjectMap.set(chId, chName);
          if (chId.endsWith('@g.us')) {
            groupCache.set(`${state.sessionKey}:${chId}`, { subject: chName, ts: Date.now() });
          } else if (!state.contactNames.has(chId)) {
            state.contactNames.set(chId, chName);
          }
        }
        const chLid = normalizeJidUser(ch?.lidJid || (chId.endsWith('@lid') ? chId : ''));
        const chPn = normalizeJidUser(ch?.pnJid || (chId.endsWith('@s.whatsapp.net') ? chId : ''));
        if (chLid && chPn) state.lidToPn.set(chLid, chPn);
        if (!chId.endsWith('@g.us') && (chLid || chPn)) recordLidMapping(state, chLid, chPn, chName);
      }

      const nowUnix = Math.floor(Date.now() / 1000);
      const cutoffUnix = HISTORY_SYNC_DAYS > 0 ? (nowUnix - HISTORY_SYNC_DAYS * 86400) : 0;
      const byChat = new Map();

      for (const m of messages || []) {
        try {
          const remoteJid = String(m?.key?.remoteJid || '').trim();
          if (!remoteJid || remoteJid === 'status@broadcast' || remoteJid.endsWith('@broadcast') || remoteJid.endsWith('@newsletter')) {
            continue;
          }
          const ts = parseMsgTimestamp(m.messageTimestamp);
          if (cutoffUnix > 0 && ts > 0 && ts < cutoffUnix) {
            continue;
          }
          const details = extractMessageDetails(m);
          if (!details) continue;

          const isGroup = remoteJid.endsWith('@g.us');
          const fromMe = Boolean(m.key?.fromMe);
          const wamid = String(m.key?.id || '').trim();
          const remoteJidAlt = String(m.key?.remoteJidAlt || m.key?.senderPn || state.lidToPn.get(remoteJid) || '').trim();
          const groupSubject = isGroup
            ? (chatSubjectMap.get(remoteJid) || groupCache.get(`${state.sessionKey}:${remoteJid}`)?.subject || '')
            : '';
          const pushName = String(m.pushName || '').trim();
          const contactName = isGroup
            ? groupSubject
            : (state.contactNames.get(remoteJid) || (remoteJidAlt ? state.contactNames.get(remoteJidAlt) : '') || (!fromMe ? pushName : '') || '');
          const participantJid = isGroup ? String(m.key?.participant || m.participant || '').trim() : '';
          const participantName = isGroup ? (pushName || (participantJid ? (state.contactNames.get(participantJid) || '') : '')) : '';

          const item = {
            wa_message_id: wamid,
            remote_jid: remoteJid,
            remote_jid_alt: remoteJidAlt,
            from_me: fromMe,
            push_name: pushName,
            contact_name: contactName,
            group_subject: groupSubject,
            participant_jid: participantJid,
            participant_name: participantName,
            msg_type: details.msgType,
            body: details.body,
            media_name: details.mediaName || undefined,
            quoted_wa_msg_id: details.quotedWaMsgId || undefined,
            quoted_body: details.quotedBody || undefined,
            timestamp: ts > 0 ? ts : nowUnix,
          };

          if (!byChat.has(remoteJid)) byChat.set(remoteJid, []);
          byChat.get(remoteJid).push(item);
        } catch {}
      }

      const selected = [];
      for (const list of byChat.values()) {
        list.sort((a, b) => a.timestamp - b.timestamp);
        const sliced = list.length > HISTORY_MAX_PER_CHAT ? list.slice(-HISTORY_MAX_PER_CHAT) : list;
        for (const it of sliced) selected.push(it);
      }
      selected.sort((a, b) => a.timestamp - b.timestamp);
      const finalItems = selected.length > HISTORY_MAX_TOTAL ? selected.slice(-HISTORY_MAX_TOTAL) : selected;

      let totalSent = 0;
      for (let i = 0; i < finalItems.length; i += HISTORY_BATCH_SIZE) {
        const chunk = finalItems.slice(i, i + HISTORY_BATCH_SIZE);
        const ok = await postWebhook({
          event: 'history_batch',
          session_key: state.sessionKey,
          is_latest: Boolean(isLatest) && (i + HISTORY_BATCH_SIZE >= finalItems.length),
          progress: progress ?? null,
          items: chunk,
        });
        if (ok) totalSent += chunk.length;
      }

      state.historySyncedCount += totalSent;
      state.lastHistorySyncAt = new Date().toISOString();
      console.log(`[wa-gateway] history_sync session=${state.sessionKey} chats=${(chats || []).length} raw=${(messages || []).length} sent=${totalSent} progress=${progress ?? ''}`);
      if (totalSent > 0) {
        broadcastWs(state.sessionKey, {
          event: 'history_sync',
          session_key: state.sessionKey,
          imported: totalSent,
        });
      }
    } catch (err) {
      logger.error({ err: String(err), session: state.sessionKey }, 'Error processing messaging-history.set');
    }
  });

  sock.ev.on('messages.upsert', async ({ messages, type }) => {
    if (type !== 'notify' && type !== 'append') return;
    for (const m of messages || []) {
      try {
        const remoteJid = String(m.key?.remoteJid || '');
        if (!remoteJid || remoteJid === 'status@broadcast' || remoteJid.endsWith('@broadcast') || remoteJid.endsWith('@newsletter')) {
          continue;
        }
        const unwrapped = unwrapMessage(m.message);
        const protoMsg = unwrapped?.protocolMessage;
        if (protoMsg && (protoMsg.type === proto.Message.ProtocolMessage.Type.REVOKE || protoMsg.type === 0) && protoMsg.key?.id) {
          const revokedId = String(protoMsg.key.id);
          const revEv = {
            event: 'revoke',
            session_key: state.sessionKey,
            wa_message_id: revokedId,
            remote_jid: remoteJid,
          };
          await postWebhook(revEv);
          broadcastWs(state.sessionKey, revEv);
          continue;
        }
        const reactMsg = unwrapped?.reactionMessage;
        if (reactMsg?.key?.id) {
          const isGroup = remoteJid.endsWith('@g.us');
          const reactEv = {
            event: 'reaction',
            session_key: state.sessionKey,
            remote_jid: remoteJid,
            target_wa_msg_id: String(reactMsg.key.id),
            emoji: String(reactMsg.text || ''),
            from_me: Boolean(m.key?.fromMe),
            participant_jid: isGroup ? String(m.key?.participant || m.participant || '') : '',
            push_name: String(m.pushName || ''),
          };
          await postWebhook(reactEv);
          broadcastWs(state.sessionKey, reactEv);
          continue;
        }
        if (m.key?.id && m.message) {
          rememberMessage(state, m.key, m.message);
        }
        const details = extractMessageDetails(m);
        if (!details) continue;

        const isGroup = remoteJid.endsWith('@g.us');
        const fromMe = Boolean(m.key?.fromMe);
        const wamid = String(m.key?.id || '');
        const groupSubject = isGroup ? await getGroupSubject(state, remoteJid) : '';
        const normRemote = normalizeJidUser(remoteJid);
        const remoteJidAlt = String(m.key?.remoteJidAlt || m.key?.senderPn || (!isGroup ? (state.lidToPn.get(normRemote) || '') : '')).trim();
        const participantJid = isGroup ? String(m.key?.participant || m.participant || '') : '';
        if (!isGroup) {
          const normAlt = normalizeJidUser(remoteJidAlt);
          const lidCand = normRemote.endsWith('@lid') ? normRemote : (normAlt.endsWith('@lid') ? normAlt : '');
          const pnCand = normRemote.endsWith('@s.whatsapp.net') ? normRemote : (normAlt.endsWith('@s.whatsapp.net') ? normAlt : '');
          const pushCand = !fromMe ? String(m.pushName || '').trim() : '';
          if (lidCand || pnCand) recordLidMapping(state, lidCand, pnCand, pushCand);
        }

        let mediaBase64 = '';
        if (details.hasDownloadableMedia) {
          try {
            const rawMsgSize = Number(
              m.message?.imageMessage?.fileLength ||
              m.message?.documentMessage?.fileLength ||
              m.message?.videoMessage?.fileLength ||
              m.message?.audioMessage?.fileLength || 0
            );
            if (rawMsgSize <= MAX_MEDIA_BYTES) {
              const buf = await downloadMediaMessage(m, 'buffer', {}, { logger, reuploadRequest: sock.updateMediaMessage });
              if (buf && buf.length > 0 && buf.length <= MAX_MEDIA_BYTES) {
                mediaBase64 = buf.toString('base64');
              }
            }
          } catch (dlErr) {
            logger.warn({ err: String(dlErr), wamid }, 'Media download skipped');
          }
        }

        const payload = {
          event: 'message',
          session_key: state.sessionKey,
          wa_message_id: wamid,
          remote_jid: remoteJid,
          remote_jid_alt: remoteJidAlt,
          from_me: fromMe,
          push_name: String(m.pushName || (!fromMe ? (state.contactNames.get(normRemote) || (remoteJidAlt ? state.contactNames.get(normalizeJidUser(remoteJidAlt)) : '') || '') : '')),
          group_subject: groupSubject,
          participant_jid: participantJid,
          participant_name: isGroup ? String(m.pushName || '') : '',
          msg_type: details.msgType,
          body: details.body,
          quoted_wa_msg_id: details.quotedWaMsgId,
          quoted_body: details.quotedBody,
          media_base64: mediaBase64 || undefined,
          media_mime: mediaBase64 ? details.mediaMime : undefined,
          media_name: details.mediaName || undefined,
          timestamp: Number(m.messageTimestamp || Math.floor(Date.now() / 1000)),
        };

        await postWebhook(payload);
        broadcastWs(state.sessionKey, {
          event: 'message',
          session_key: state.sessionKey,
          remote_jid: remoteJid,
          wa_message_id: wamid,
          from_me: fromMe,
        });
      } catch (err) {
        logger.error({ err: String(err) }, 'Error processing upsert message');
      }
    }
  });

  sock.ev.on('messages.update', (updates) => {
    for (const u of updates || []) {
      const st = Number(u.update?.status || 0);
      if (!st || !u.key?.id) continue;
      let ack = '';
      if (st === 2) ack = 'sent';
      else if (st === 3) ack = 'delivered';
      else if (st >= 4) ack = 'read';
      if (!ack) continue;

      const ev = {
        event: 'ack',
        session_key: state.sessionKey,
        wa_message_id: String(u.key.id),
        ack_status: ack,
      };
      postWebhook(ev);
      broadcastWs(state.sessionKey, ev);
    }
  });
}

function enqueueSend(state, fn) {
  const run = async () => {
    // Anti-ban jitter: minimal jeda antar pesan keluar di nomor yang sama
    const gap = Date.now() - state.lastSentAt;
    const minDelay = 1200 + Math.floor(Math.random() * 1400);
    if (gap < minDelay) {
      await sleep(minDelay - gap);
    }
    const result = await fn();
    state.lastSentAt = Date.now();
    return result;
  };
  const next = state.queue.then(run, run);
  state.queue = next.catch(() => {});
  return next;
}

// --- Express HTTP API -------------------------------------------------------
const app = express();
app.use(express.json({
  limit: '25mb',
  verify: (req, _res, buf) => {
    req.rawBody = buf.toString('utf8');
  },
}));

app.get('/health', (_req, res) => {
  const list = {};
  for (const [k, st] of sessions.entries()) {
    list[k] = {
      status: st.status,
      phone_number: st.phoneNumber,
      last_error: st.lastError,
      consecutive_405: st.consecutive405,
      wa_version: formatWaVersion(st.lastUsedWaVersion) || null,
      history_synced: st.historySyncedCount,
      last_history_sync_at: st.lastHistorySyncAt,
    };
  }
  res.json({
    ok: true,
    uptime_sec: Math.round(process.uptime()),
    baileys_version: BAILEYS_PKG_VERSION,
    ...waVersionManager.getSnapshot(),
    sessions: list,
  });
});

app.get('/sessions', verifyHmacReq, (_req, res) => {
  const list = {};
  for (const [k, st] of sessions.entries()) {
    list[k] = {
      status: st.status,
      qr_code: st.qrCode,
      pairing_code: st.pairingCode,
      phone_number: st.phoneNumber,
      last_error: st.lastError,
      consecutive_405: st.consecutive405,
      wa_version: formatWaVersion(st.lastUsedWaVersion) || null,
      history_synced: st.historySyncedCount,
      last_history_sync_at: st.lastHistorySyncAt,
    };
  }
  res.json({ ok: true, data: list });
});

app.post('/version/refresh', verifyHmacReq, async (req, res) => {
  try {
    const verInfo = await waVersionManager.getVersion({ forceRefresh: true });
    const wantReconnect = req.body?.reconnect_disconnected !== false;
    const rawKeys = Array.isArray(req.body?.session_keys) ? req.body.session_keys : null;
    const allowSet = rawKeys
      ? new Set(rawKeys.map((k) => String(k || '').replace(/[^a-zA-Z0-9_-]/g, '')).filter(Boolean))
      : null;

    const candidates = new Set(sessions.keys());
    try {
      for (const entry of fs.readdirSync(AUTH_DIR, { withFileTypes: true })) {
        if (entry.isDirectory() && entry.name) {
          candidates.add(entry.name);
        }
      }
    } catch {}

    const reconnected = [];
    if (wantReconnect) {
      let idx = 0;
      for (const key of candidates) {
        if (allowSet && !allowSet.has(key)) continue;
        if (!hasSavedCreds(key)) continue;
        const st = sessions.get(key);
        if (st && (st.status === 'connected' || st.status === 'connecting' || st.status === 'qr')) {
          continue;
        }
        if (st) {
          st.consecutive405 = 0;
          st.reconnectAttempts = 0;
          if (st.reconnectTimer) {
            clearTimeout(st.reconnectTimer);
            st.reconnectTimer = null;
          }
        }
        reconnected.push(key);
        const delayMs = idx * 300;
        idx += 1;
        setTimeout(() => {
          startSession(key, { forceVersionRefresh: false }).catch((e) =>
            logger.error({ err: String(e), key }, 'Manual refresh reconnect failed')
          );
        }, delayMs);
      }
    }

    return res.json({
      ok: true,
      data: {
        ...waVersionManager.getSnapshot(),
        is_live: verInfo.isLive,
        reconnected,
      },
    });
  } catch (err) {
    return res.status(500).json({ ok: false, error: String(err.message || err) });
  }
});

app.post('/sessions/start', verifyHmacReq, async (req, res) => {
  try {
    const key = String(req.body?.session_key || '').trim();
    if (!key) return res.status(400).json({ ok: false, error: 'session_key wajib diisi' });
    await startSession(key);
    const st = sessions.get(key);
    return res.json({
      ok: true,
      data: { status: st.status, qr_code: st.qrCode, phone_number: st.phoneNumber },
    });
  } catch (err) {
    return res.status(500).json({ ok: false, error: String(err.message || err) });
  }
});

app.post('/sessions/pairing-code', verifyHmacReq, async (req, res) => {
  try {
    const key = String(req.body?.session_key || '').trim();
    const phone = String(req.body?.phone_number || '').replace(/\D+/g, '');
    if (!key || !phone) {
      return res.status(400).json({ ok: false, error: 'session_key dan phone_number wajib diisi' });
    }
    let st = sessions.get(key);
    if (!st || !st.sock) {
      await startSession(key);
      await sleep(1200);
      st = sessions.get(key);
    }
    if (!st?.sock) {
      return res.status(400).json({ ok: false, error: 'Socket belum siap, coba beberapa detik lagi.' });
    }
    const code = await st.sock.requestPairingCode(phone);
    st.pairingCode = code;
    postWebhook({
      event: 'connection',
      session_key: st.sessionKey,
      status: st.status,
      pairing_code: code,
    });
    return res.json({ ok: true, data: { pairing_code: code } });
  } catch (err) {
    return res.status(500).json({ ok: false, error: String(err.message || err) });
  }
});

app.post('/sessions/logout', verifyHmacReq, async (req, res) => {
  try {
    const key = String(req.body?.session_key || '').trim();
    const st = sessions.get(key);
    if (st) {
      if (st.reconnectTimer) clearTimeout(st.reconnectTimer);
      st.closing = true;
      if (st.sock) {
        try { await st.sock.logout(); } catch {}
        try { st.sock.end(undefined); } catch {}
        st.sock = null;
      }
      st.status = 'disconnected';
      st.qrCode = null;
      st.pairingCode = null;
      if (st.msgStoreSaveTimer) {
        clearTimeout(st.msgStoreSaveTimer);
        st.msgStoreSaveTimer = null;
      }
      st.msgStore.clear();
      st.msgStoreLoaded = false;
      const sessionAuthPath = path.join(AUTH_DIR, st.sessionKey);
      try { fs.rmSync(sessionAuthPath, { recursive: true, force: true }); } catch {}
      postWebhook({ event: 'connection', session_key: st.sessionKey, status: 'disconnected' });
    }
    return res.json({ ok: true });
  } catch (err) {
    return res.status(500).json({ ok: false, error: String(err.message || err) });
  }
});

app.post('/groups/participants', verifyHmacReq, async (req, res) => {
  try {
    const sessionKey = String(req.body?.session_key || '').trim();
    const groupJid = String(req.body?.group_jid || '').trim();
    const forceRefresh = Boolean(req.body?.force_refresh);
    const st = sessions.get(sessionKey);
    if (!st || !st.sock || st.status !== 'connected') {
      return res.status(409).json({ ok: false, error: 'Nomor WhatsApp belum terhubung.' });
    }
    if (!groupJid || !groupJid.endsWith('@g.us')) {
      return res.status(400).json({ ok: false, error: 'group_jid tidak valid' });
    }

    const cacheKey = `${sessionKey}:${groupJid}`;
    const cached = groupParticipantsCache.get(cacheKey);
    if (!forceRefresh && cached && (Date.now() - cached.ts) < 5 * 60 * 1000) {
      return res.json({ ok: true, data: { subject: cached.subject, participants: cached.participants, cached: true } });
    }

    const meta = await st.sock.groupMetadata(groupJid);
    const subject = String(meta?.subject || '').trim();
    if (subject) {
      groupCache.set(cacheKey, { subject, ts: Date.now() });
    }
    const selfPn = normalizeJidUser(st.sock?.user?.id || '');
    const selfLid = normalizeJidUser(st.sock?.user?.lid || '');
    const list = [];

    for (const p of meta?.participants || []) {
      const rawId = normalizeJidUser(p?.id || '');
      const rawPhoneJid = normalizeJidUser(
        p?.phoneNumber
        || (p?.jid && String(p.jid).endsWith('@s.whatsapp.net') ? p.jid : '')
        || (rawId.endsWith('@s.whatsapp.net') ? rawId : (st.lidToPn.get(rawId) || ''))
      );
      const rawLidJid = normalizeJidUser(p?.lid || (rawId.endsWith('@lid') ? rawId : ''));
      const mentionJid = rawId || rawPhoneJid || rawLidJid;
      if (!mentionJid) continue;
      if (rawLidJid && rawPhoneJid && !st.lidToPn.has(rawLidJid)) {
        st.lidToPn.set(rawLidJid, rawPhoneJid);
      }
      const token = mentionJid.split('@')[0];
      const phone = rawPhoneJid ? rawPhoneJid.split('@')[0].replace(/\D+/g, '') : '';
      const name = String(
        st.contactNames.get(rawId)
        || (rawPhoneJid ? st.contactNames.get(rawPhoneJid) : '')
        || (rawLidJid ? st.contactNames.get(rawLidJid) : '')
        || p?.notify
        || p?.name
        || ''
      ).trim();
      const isSelf = Boolean(
        (selfPn && (rawId === selfPn || rawPhoneJid === selfPn))
        || (selfLid && (rawId === selfLid || rawLidJid === selfLid))
      );
      list.push({
        jid: mentionJid,
        pn_jid: rawPhoneJid,
        lid_jid: rawLidJid,
        token,
        phone,
        name,
        admin: String(p?.admin || ''),
        is_self: isSelf,
      });
    }

    groupParticipantsCache.set(cacheKey, { subject, participants: list, ts: Date.now() });
    return res.json({ ok: true, data: { subject, participants: list, cached: false } });
  } catch (err) {
    logger.warn({ err: String(err) }, '/groups/participants failed');
    return res.status(500).json({ ok: false, error: String(err.message || err) });
  }
});

app.post('/send', verifyHmacReq, async (req, res) => {
  try {
    const {
      session_key: sessionKey,
      to,
      fallback_to: fallbackTo = '',
      msg_type: msgType = 'text',
      body = '',
      mentions = [],
      quoted_wa_msg_id: quotedId = '',
      quoted_from_me: quotedFromMe = false,
      quoted_participant: quotedParticipant = '',
      quoted_body: quotedBody = '',
      media_base64: mediaB64 = '',
      media_mime: mediaMime = '',
      media_name: mediaName = 'file',
    } = req.body || {};
    const cleanMentions = sanitizeMentionJids(mentions);

    const st = sessions.get(String(sessionKey || '').trim());
    if (!st || !st.sock || st.status !== 'connected') {
      return res.status(409).json({ ok: false, error: 'Nomor WhatsApp belum terhubung (silakan scan QR terlebih dahulu).' });
    }
    const targetJid = String(to || '').includes('@')
      ? String(to)
      : `${String(to || '').replace(/\D+/g, '')}@s.whatsapp.net`;
    const cleanFallback = String(fallbackTo || '').trim();
    const fallbackJid = cleanFallback
      ? (cleanFallback.includes('@') ? cleanFallback : `${cleanFallback.replace(/\D+/g, '')}@s.whatsapp.net`)
      : '';

    const sent = await enqueueSend(st, async () => {
      try {
        await st.sock.presenceSubscribe(targetJid);
        await st.sock.sendPresenceUpdate('composing', targetJid);
        await sleep(500 + Math.floor(Math.random() * 500));
        await st.sock.sendPresenceUpdate('paused', targetJid);
      } catch {}

      let msgPayload;
      if (mediaB64) {
        const rawBuf = Buffer.from(String(mediaB64), 'base64');
        if (msgType === 'image') {
          let imgBuf = rawBuf;
          let outMime = mediaMime || 'image/jpeg';
          try {
            // WhatsApp imageMessage wajib JPEG/PNG (khususnya .webp tidak tampil di HP jika dikirim sebagai image/webp)
            imgBuf = await sharp(rawBuf)
              .rotate()
              .resize({ width: 1920, height: 1920, fit: 'inside', withoutEnlargement: true })
              .flatten({ background: '#ffffff' })
              .jpeg({ quality: 85 })
              .toBuffer();
            outMime = 'image/jpeg';
          } catch (convErr) {
            logger.warn({ err: String(convErr) }, 'Sharp image normalize failed, using raw buffer');
          }
          msgPayload = { image: imgBuf, caption: String(body || ''), mimetype: outMime };
        } else if (msgType === 'video') {
          msgPayload = { video: rawBuf, caption: String(body || ''), mimetype: mediaMime || 'video/mp4' };
        } else if (msgType === 'audio') {
          msgPayload = { audio: rawBuf, mimetype: mediaMime || 'audio/ogg', ptt: false };
        } else {
          msgPayload = { document: rawBuf, fileName: String(mediaName || 'dokumen.pdf'), mimetype: mediaMime || 'application/pdf', caption: String(body || '') };
        }
      } else {
        msgPayload = { text: String(body || '') };
      }
      if (cleanMentions.length > 0 && msgType !== 'audio') {
        msgPayload.mentions = cleanMentions;
      }

      const sendOpts = {};
      if (quotedId) {
        const cachedQuoted = lookupMessage(st, { id: quotedId });
        const fallbackQuotedMsg = { conversation: String(quotedBody || '').trim() || ' ' };
        const quotedMsgObj = isUsableQuotedMessage(cachedQuoted) ? cachedQuoted : fallbackQuotedMsg;
        sendOpts.quoted = {
          key: {
            remoteJid: targetJid,
            id: String(quotedId),
            fromMe: Boolean(quotedFromMe),
            ...(quotedParticipant && targetJid.endsWith('@g.us') ? { participant: String(quotedParticipant) } : {}),
          },
          message: quotedMsgObj,
        };
        if (Boolean(quotedFromMe) && targetJid.endsWith('@lid') && st.sock?.user?.lid) {
          sendOpts.userJid = normalizeJidUser(st.sock.user.lid);
        }
      }
      let result;
      try {
        result = await st.sock.sendMessage(targetJid, msgPayload, sendOpts);
      } catch (sendErr) {
        if (targetJid.endsWith('@lid') && fallbackJid && fallbackJid !== targetJid) {
          logger.warn({ err: String(sendErr), targetJid, fallbackJid }, 'Send via @lid failed, falling back to canonical JID');
          if (sendOpts.quoted?.key) {
            sendOpts.quoted.key.remoteJid = fallbackJid;
            if (!fallbackJid.endsWith('@lid')) {
              delete sendOpts.userJid;
            }
          }
          result = await st.sock.sendMessage(fallbackJid, msgPayload, sendOpts);
        } else {
          throw sendErr;
        }
      }
      if (result?.key?.id && result?.message) {
        rememberMessage(st, result.key, result.message);
      }
      return result;
    });

    return res.json({
      ok: true,
      data: { wa_message_id: String(sent?.key?.id || '') },
    });
  } catch (err) {
    logger.error({ err: String(err) }, '/send failed');
    return res.status(500).json({ ok: false, error: String(err.message || err) });
  }
});

app.post('/delete', verifyHmacReq, async (req, res) => {
  try {
    const {
      session_key: sessionKey,
      to,
      fallback_to: fallbackTo = '',
      wa_message_id: waMessageId = '',
      from_me: fromMe = true,
      participant = '',
    } = req.body || {};

    const st = sessions.get(String(sessionKey || '').trim());
    if (!st || !st.sock || st.status !== 'connected') {
      return res.status(409).json({ ok: false, error: 'Nomor WhatsApp belum terhubung.' });
    }
    const cleanWamid = String(waMessageId || '').trim();
    if (!cleanWamid) {
      return res.status(400).json({ ok: false, error: 'wa_message_id wajib diisi.' });
    }

    const targetJid = String(to || '').includes('@')
      ? String(to)
      : `${String(to || '').replace(/\D+/g, '')}@s.whatsapp.net`;
    const cleanFallback = String(fallbackTo || '').trim();
    const fallbackJid = cleanFallback
      ? (cleanFallback.includes('@') ? cleanFallback : `${cleanFallback.replace(/\D+/g, '')}@s.whatsapp.net`)
      : '';

    await enqueueSend(st, async () => {
      const delKey = {
        remoteJid: targetJid,
        fromMe: Boolean(fromMe),
        id: cleanWamid,
        ...(participant && targetJid.endsWith('@g.us') ? { participant: String(participant) } : {}),
      };
      try {
        await st.sock.sendMessage(targetJid, { delete: delKey });
      } catch (delErr) {
        if (targetJid.endsWith('@lid') && fallbackJid && fallbackJid !== targetJid) {
          logger.warn({ err: String(delErr), targetJid, fallbackJid }, 'Delete via @lid failed, falling back to canonical JID');
          await st.sock.sendMessage(fallbackJid, { delete: { ...delKey, remoteJid: fallbackJid } });
        } else {
          throw delErr;
        }
      }
    });

    broadcastWs(st.sessionKey, {
      event: 'revoke',
      session_key: st.sessionKey,
      wa_message_id: cleanWamid,
      remote_jid: targetJid,
    });
    return res.json({ ok: true, data: { revoked: true } });
  } catch (err) {
    logger.error({ err: String(err) }, '/delete failed');
    return res.status(500).json({ ok: false, error: String(err.message || err) });
  }
});

app.post('/react', verifyHmacReq, async (req, res) => {
  try {
    const {
      session_key: sessionKey,
      to,
      fallback_to: fallbackTo = '',
      wa_message_id: waMessageId = '',
      from_me: fromMe = false,
      participant = '',
      emoji = '',
    } = req.body || {};

    const st = sessions.get(String(sessionKey || '').trim());
    if (!st || !st.sock || st.status !== 'connected') {
      return res.status(409).json({ ok: false, error: 'Nomor WhatsApp belum terhubung.' });
    }
    const cleanWamid = String(waMessageId || '').trim();
    if (!cleanWamid) {
      return res.status(400).json({ ok: false, error: 'wa_message_id wajib diisi.' });
    }

    const targetJid = String(to || '').includes('@')
      ? String(to)
      : `${String(to || '').replace(/\D+/g, '')}@s.whatsapp.net`;
    const cleanFallback = String(fallbackTo || '').trim();
    const fallbackJid = cleanFallback
      ? (cleanFallback.includes('@') ? cleanFallback : `${cleanFallback.replace(/\D+/g, '')}@s.whatsapp.net`)
      : '';

    await enqueueSend(st, async () => {
      const reactKey = {
        remoteJid: targetJid,
        fromMe: Boolean(fromMe),
        id: cleanWamid,
        ...(participant && targetJid.endsWith('@g.us') ? { participant: String(participant) } : {}),
      };
      const cleanEmoji = String(emoji || '');
      try {
        await st.sock.sendMessage(targetJid, { react: { text: cleanEmoji, key: reactKey } });
      } catch (reactErr) {
        if (targetJid.endsWith('@lid') && fallbackJid && fallbackJid !== targetJid) {
          logger.warn({ err: String(reactErr), targetJid, fallbackJid }, 'React via @lid failed, falling back to canonical JID');
          await st.sock.sendMessage(fallbackJid, { react: { text: cleanEmoji, key: { ...reactKey, remoteJid: fallbackJid } } });
        } else {
          throw reactErr;
        }
      }
    });

    return res.json({ ok: true });
  } catch (err) {
    logger.error({ err: String(err) }, '/react failed');
    return res.status(500).json({ ok: false, error: String(err.message || err) });
  }
});

app.post('/render-svg', verifyHmacReq, async (req, res) => {
  try {
    const svg = String(req.body?.svg || '');
    if (!svg || !svg.includes('<svg') || svg.length > 2 * 1024 * 1024) {
      return res.status(400).json({ ok: false, error: 'Payload SVG tidak valid' });
    }
    const pngBuf = await sharp(Buffer.from(svg, 'utf8'), { density: 144 }).png().toBuffer();
    return res.json({ ok: true, data: { png_base64: pngBuf.toString('base64') } });
  } catch (err) {
    return res.status(500).json({ ok: false, error: String(err.message || err) });
  }
});

// --- HTTP + WebSocket Server ------------------------------------------------
const server = http.createServer(app);
const wss = new WebSocketServer({ server, path: '/ws' });

wss.on('connection', (ws, req) => {
  const url = new URL(req.url || '/ws', `http://${HOST}:${PORT}`);
  const tok = url.searchParams.get('token') || '';
  const auth = verifyWsToken(tok);
  if (!auth) {
    ws.close(4001, 'Unauthorized');
    return;
  }
  if (!auth.keys || auth.keys.size === 0) {
    ws.close(4003, 'No authorized sessions');
    return;
  }
  const client = { ws, cid: auth.cid, keys: auth.keys };
  wsClients.add(client);
  ws.send(JSON.stringify({ event: 'ws_ready', keys: Array.from(auth.keys) }));
  ws.on('close', () => wsClients.delete(client));
  ws.on('error', () => wsClients.delete(client));
});

server.listen(PORT, HOST, () => {
  console.log(`[wa-gateway] Listening on http://${HOST}:${PORT} (WS /ws)`);
  const versionRefreshTimer = setInterval(() => {
    waVersionManager.getVersion({ forceRefresh: true }).catch(() => {});
  }, 6 * 3600 * 1000);
  if (typeof versionRefreshTimer.unref === 'function') {
    versionRefreshTimer.unref();
  }
  // Hangatkan versi WA Web sekali, lalu restore semua session tersimpan bertahap (stagger)
  (async () => {
    await waVersionManager.getVersion({ forceRefresh: true }).catch(() => {});
    let savedKeys = [];
    try {
      savedKeys = fs.readdirSync(AUTH_DIR, { withFileTypes: true })
        .filter((entry) => entry.isDirectory() && entry.name && hasSavedCreds(entry.name))
        .map((entry) => entry.name)
        .sort();
    } catch (err) {
      logger.error({ err: String(err) }, 'Failed scanning AUTH_DIR');
      return;
    }
    if (savedKeys.length) {
      console.log(`[wa-gateway] Restoring ${savedKeys.length} session(s) with ${STARTUP_STAGGER_MS}ms stagger`);
    }
    for (let idx = 0; idx < savedKeys.length; idx++) {
      if (shuttingDown) break;
      if (idx > 0 && STARTUP_STAGGER_MS > 0) {
        await sleep(STARTUP_STAGGER_MS);
      }
      if (shuttingDown) break;
      const key = savedKeys[idx];
      startSession(key).catch((e) => logger.error({ err: String(e), key }, 'Restore session failed'));
    }
  })();
});

function shutdown() {
  shuttingDown = true;
  for (const st of sessions.values()) {
    st.closing = true;
    if (st.reconnectTimer) clearTimeout(st.reconnectTimer);
    if (st.msgStoreSaveTimer) clearTimeout(st.msgStoreSaveTimer);
    if (st.lidCacheSaveTimer) clearTimeout(st.lidCacheSaveTimer);
    if (st.lidSyncTimer) clearTimeout(st.lidSyncTimer);
    try { st.sock?.end(undefined); } catch {}
  }
  server.close(() => process.exit(0));
  setTimeout(() => process.exit(0), 2000);
}
process.on('SIGINT', shutdown);
process.on('SIGTERM', shutdown);
