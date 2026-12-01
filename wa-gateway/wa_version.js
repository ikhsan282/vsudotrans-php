/**
 * VSudoTrans WA Gateway — Resilient WhatsApp Web Version Resolver & 405 Recovery Helpers
 *
 * Mencegah disconnect loop `kode 405` saat WhatsApp menaikkan versi protokol web:
 * 1. Prioritaskan versi live dari `web.whatsapp.com/sw.js` (dengan header Sec-Fetch-* Service Worker)
 *    dan header `reporting-endpoints` / `report-to` (`cv=...`) pada `web.whatsapp.com`.
 * 2. Tolak versi usang (< 2.3000.1000000000 seperti legacy 2.2413.51) & hasil fallback gagal (isLatest = false).
 * 3. Invalidate cache langsung ketika terjadi kode 405 + backoff bertahap.
 */

export const DEFAULT_WA_BROWSER_UA =
  'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/136.0.0.0 Safari/537.36';

const SCHEDULE_405_MS = [5000, 12000, 25000, 45000, 120000, 300000];

export function isValidWaVersionTuple(v) {
  return (
    Array.isArray(v) &&
    v.length === 3 &&
    v.every((n) => Number.isInteger(n) && n > 0)
  );
}

export function isModernWaWebVersion(v) {
  return (
    isValidWaVersionTuple(v) &&
    v[0] >= 2 &&
    v[1] >= 3000 &&
    v[2] >= 1_000_000_000
  );
}

export function parseWaVersionString(raw) {
  if (isValidWaVersionTuple(raw)) {
    return [raw[0], raw[1], raw[2]];
  }
  const s = String(raw ?? '').trim();
  if (!s) return null;
  const parts = s.split(/[.,]/).map((p) => p.trim());
  if (parts.length !== 3 || parts.some((p) => !/^\d+$/.test(p))) {
    return null;
  }
  const tuple = parts.map((p) => Number(p));
  return isValidWaVersionTuple(tuple) ? tuple : null;
}

export function formatWaVersion(tuple) {
  return isValidWaVersionTuple(tuple) ? tuple.join('.') : '';
}

export function extractClientRevisionFromSw(jsText) {
  const txt = String(jsText ?? '');
  if (!txt) return null;
  const match = txt.match(/\\?"client_revision\\?"\s*:\s*(\d+)/);
  if (!match?.[1]) return null;
  const rev = Number(match[1]);
  const tuple = [2, 3000, rev];
  return isModernWaWebVersion(tuple) ? tuple : null;
}

function readHeaderCaseInsensitive(headers, targetKey) {
  if (!headers) return '';
  if (typeof headers.get === 'function') {
    return String(headers.get(targetKey) ?? '');
  }
  const needle = targetKey.toLowerCase();
  for (const [k, v] of Object.entries(headers)) {
    if (String(k).toLowerCase() === needle && v !== undefined && v !== null) {
      return Array.isArray(v) ? v.join(', ') : String(v);
    }
  }
  return '';
}

export function extractClientRevisionFromHeaders(headers) {
  if (!headers) return null;
  const raw =
    readHeaderCaseInsensitive(headers, 'reporting-endpoints') ||
    readHeaderCaseInsensitive(headers, 'report-to');
  if (!raw) return null;
  const match = raw.match(/[?&]cv=(\d{9,12})\b/);
  if (!match?.[1]) return null;
  const rev = Number(match[1]);
  const tuple = [2, 3000, rev];
  return isModernWaWebVersion(tuple) ? tuple : null;
}

export function compute405BackoffMs(consecutive405, jitterFn = Math.random) {
  const n = Math.max(1, Number(consecutive405) || 1);
  const idx = Math.min(SCHEDULE_405_MS.length - 1, n - 1);
  const base = SCHEDULE_405_MS[idx];
  const r = typeof jitterFn === 'function' ? Number(jitterFn()) : 0;
  const safeR = Number.isFinite(r) ? Math.min(1, Math.max(0, r)) : 0;
  return base + Math.floor(safeR * 1500);
}

function makeTimeoutSignal(ms) {
  return typeof AbortSignal !== 'undefined' && typeof AbortSignal.timeout === 'function'
    ? AbortSignal.timeout(ms)
    : undefined;
}

const SW_JS_HEADERS = {
  'User-Agent': DEFAULT_WA_BROWSER_UA,
  Accept: '*/*',
  'Sec-Fetch-Dest': 'serviceworker',
  'Sec-Fetch-Mode': 'same-origin',
  'Sec-Fetch-Site': 'same-origin',
  'Service-Worker': 'script',
};

export function createWaVersionManager(opts = {}) {
  const envVersionRaw = opts.envVersion ?? '';
  const ttlMs = Math.max(60_000, Number(opts.ttlMs ?? 2 * 3600 * 1000));
  const invalidationCooldownMs = Math.max(0, Number(opts.invalidationCooldownMs ?? 15_000));
  const fetchFn = opts.fetchFn ?? globalThis.fetch;
  const fetchLatestWaWebVersionFn = opts.fetchLatestWaWebVersionFn ?? null;
  const fetchLatestBaileysVersionFn = opts.fetchLatestBaileysVersionFn ?? null;
  const bundledVersion = isValidWaVersionTuple(opts.bundledVersion)
    ? [...opts.bundledVersion]
    : null;
  const nowFn = opts.nowFn ?? (() => Date.now());
  const logFn = typeof opts.logFn === 'function' ? opts.logFn : () => {};

  let cachedVersion = null;
  let cachedSource = 'none';
  let cachedAt = 0;
  let lastInvalidatedAt = 0;
  let inFlight = null;

  async function tryFetchSwJs() {
    if (typeof fetchFn !== 'function') return null;
    try {
      const resp = await fetchFn('https://web.whatsapp.com/sw.js', {
        headers: SW_JS_HEADERS,
        signal: makeTimeoutSignal(8000),
      });
      if (!resp) return null;
      if (resp.ok) {
        const text = await resp.text();
        const version = extractClientRevisionFromSw(text);
        if (isModernWaWebVersion(version)) {
          return { version, source: 'wa_web_sw', isLive: true };
        }
      }
      const fromHdr = extractClientRevisionFromHeaders(resp.headers);
      if (isModernWaWebVersion(fromHdr)) {
        return { version: fromHdr, source: 'wa_web_header', isLive: true };
      }
    } catch (err) {
      logFn('debug', `sw.js fetch failed: ${String(err?.message || err)}`);
    }
    return null;
  }

  async function tryFetchWaWebHeaders() {
    if (typeof fetchFn !== 'function') return null;
    try {
      const resp = await fetchFn('https://web.whatsapp.com/', {
        method: 'HEAD',
        headers: {
          'User-Agent': DEFAULT_WA_BROWSER_UA,
          Accept: 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
          'Sec-Fetch-Dest': 'document',
          'Sec-Fetch-Mode': 'navigate',
          'Sec-Fetch-Site': 'none',
        },
        signal: makeTimeoutSignal(8000),
      });
      if (!resp) return null;
      const version = extractClientRevisionFromHeaders(resp.headers);
      if (isModernWaWebVersion(version)) {
        return { version, source: 'wa_web_header', isLive: true };
      }
    } catch (err) {
      logFn('debug', `web.whatsapp.com HEAD failed: ${String(err?.message || err)}`);
    }
    return null;
  }

  async function resolveLive() {
    const envParsed = parseWaVersionString(envVersionRaw);
    if (envParsed) {
      return { version: envParsed, source: 'env', isLive: true };
    }

    const fromSw = await tryFetchSwJs();
    if (fromSw) return fromSw;

    const fromHdr = await tryFetchWaWebHeaders();
    if (fromHdr) return fromHdr;

    if (typeof fetchLatestWaWebVersionFn === 'function') {
      try {
        const res = await fetchLatestWaWebVersionFn({
          headers: SW_JS_HEADERS,
          timeout: 8000,
        });
        if (res?.isLatest === true && isModernWaWebVersion(res.version)) {
          return { version: [...res.version], source: 'baileys_wa_web', isLive: true };
        }
      } catch (err) {
        logFn('debug', `fetchLatestWaWebVersion failed: ${String(err?.message || err)}`);
      }
    }

    if (typeof fetchLatestBaileysVersionFn === 'function') {
      try {
        const res = await fetchLatestBaileysVersionFn({ timeout: 8000 });
        if (res?.isLatest === true && isModernWaWebVersion(res.version)) {
          return { version: [...res.version], source: 'baileys_github', isLive: true };
        }
      } catch (err) {
        logFn('debug', `fetchLatestBaileysVersion failed: ${String(err?.message || err)}`);
      }
    }

    if (isValidWaVersionTuple(cachedVersion)) {
      const baseSrc = cachedSource.replace(/_stale$/, '') || 'cache';
      return {
        version: [...cachedVersion],
        source: `${baseSrc}_stale`,
        isLive: false,
      };
    }

    if (bundledVersion) {
      return {
        version: [...bundledVersion],
        source: 'bundled_fallback',
        isLive: false,
      };
    }

    return { version: null, source: 'none', isLive: false };
  }

  async function getVersion({ forceRefresh = false } = {}) {
    const envParsed = parseWaVersionString(envVersionRaw);
    if (envParsed) {
      cachedVersion = envParsed;
      cachedSource = 'env';
      cachedAt = nowFn();
      return {
        version: [...envParsed],
        versionStr: formatWaVersion(envParsed),
        source: 'env',
        updatedAt: cachedAt,
        isLive: true,
      };
    }

    const now = nowFn();
    if (
      !forceRefresh &&
      isValidWaVersionTuple(cachedVersion) &&
      cachedAt > 0 &&
      now - cachedAt < ttlMs
    ) {
      return {
        version: [...cachedVersion],
        versionStr: formatWaVersion(cachedVersion),
        source: cachedSource,
        updatedAt: cachedAt,
        isLive: true,
      };
    }

    if (!inFlight) {
      inFlight = resolveLive()
        .then((res) => {
          const doneAt = nowFn();
          if (res.isLive && isValidWaVersionTuple(res.version)) {
            cachedVersion = [...res.version];
            cachedSource = res.source;
            cachedAt = doneAt;
            logFn('info', `WA version resolved: ${formatWaVersion(res.version)} (${res.source})`);
            return {
              version: [...res.version],
              versionStr: formatWaVersion(res.version),
              source: res.source,
              updatedAt: doneAt,
              isLive: true,
            };
          }
          logFn('warn', `All live WA version lookups failed; fallback=${formatWaVersion(res.version) || 'none'} (${res.source})`);
          return {
            version: res.version ? [...res.version] : null,
            versionStr: formatWaVersion(res.version),
            source: res.source,
            updatedAt: cachedAt || null,
            isLive: false,
          };
        })
        .finally(() => {
          inFlight = null;
        });
    }

    return inFlight;
  }

  function invalidateOn405(failedVersionTuple) {
    const now = nowFn();
    if (cachedAt === 0 && now - lastInvalidatedAt < invalidationCooldownMs) {
      return false;
    }
    cachedAt = 0;
    lastInvalidatedAt = now;
    const failedStr = formatWaVersion(failedVersionTuple) || 'unknown';
    logFn('warn', `WA version cache invalidated due to 405 (failed version=${failedStr})`);
    return true;
  }

  function getSnapshot() {
    const tuple = isValidWaVersionTuple(cachedVersion)
      ? [...cachedVersion]
      : bundledVersion
        ? [...bundledVersion]
        : null;
    return {
      wa_version: formatWaVersion(tuple) || null,
      wa_version_tuple: tuple,
      wa_version_source: isValidWaVersionTuple(cachedVersion)
        ? cachedSource
        : bundledVersion
          ? 'bundled_fallback'
          : 'none',
      wa_version_updated_at: cachedAt > 0 ? new Date(cachedAt).toISOString() : null,
    };
  }

  return {
    getVersion,
    invalidateOn405,
    getSnapshot,
  };
}
