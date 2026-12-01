import test from 'node:test';
import assert from 'node:assert/strict';
import {
  compute405BackoffMs,
  createWaVersionManager,
  extractClientRevisionFromHeaders,
  extractClientRevisionFromSw,
  formatWaVersion,
  isModernWaWebVersion,
  parseWaVersionString,
} from './wa_version.js';

test('parseWaVersionString, isModernWaWebVersion & extractClientRevisionFromSw handle valid and invalid inputs', () => {
  assert.deepEqual(parseWaVersionString('2.3000.1056633114'), [2, 3000, 1056633114]);
  assert.deepEqual(parseWaVersionString('2, 3000, 1056633114'), [2, 3000, 1056633114]);
  assert.equal(parseWaVersionString(''), null);
  assert.equal(parseWaVersionString('2.3000'), null);
  assert.equal(parseWaVersionString('2.0.100'), null);

  assert.equal(isModernWaWebVersion([2, 3000, 1056633114]), true);
  assert.equal(isModernWaWebVersion([2, 2413, 51]), false);
  assert.equal(isModernWaWebVersion([2, 3000, 123]), false);

  assert.equal(formatWaVersion([2, 3000, 1056633114]), '2.3000.1056633114');
  assert.equal(formatWaVersion(null), '');

  assert.deepEqual(
    extractClientRevisionFromSw('foo({"client_revision":1056633114})'),
    [2, 3000, 1056633114]
  );
  assert.deepEqual(
    extractClientRevisionFromSw('\\"client_revision\\": 1056633114'),
    [2, 3000, 1056633114]
  );
  assert.equal(extractClientRevisionFromSw('{"client_revision":2413}'), null);
  assert.equal(extractClientRevisionFromSw('no revision here'), null);
});

test('extractClientRevisionFromHeaders extracts cv revision from Headers or plain objects', () => {
  const hdrs = new Headers({
    'reporting-endpoints':
      'coop_report="https://example.com", default="https://web.whatsapp.com/ajax/whatsapp_error_reports/?device_level=unknown&cpp=C3&cv=1056633114&st=1796096086295"',
  });
  assert.deepEqual(extractClientRevisionFromHeaders(hdrs), [2, 3000, 1056633114]);

  const plainObj = {
    'Report-To':
      '{"endpoints":[{"url":"https:\\/\\/web.whatsapp.com\\/ajax\\/whatsapp_error_reports\\/?cv=1056633999&st=1"}]}',
  };
  assert.deepEqual(extractClientRevisionFromHeaders(plainObj), [2, 3000, 1056633999]);
  assert.equal(extractClientRevisionFromHeaders({ 'reporting-endpoints': 'cv=12345' }), null);
  assert.equal(extractClientRevisionFromHeaders(null), null);
});

test('env override wins over all network version lookups', async () => {
  let called = 0;
  const mgr = createWaVersionManager({
    envVersion: '2.3000.1099999999',
    fetchFn: async () => {
      called += 1;
      throw new Error('should not fetch');
    },
    bundledVersion: [2, 3000, 1000000001],
  });
  const res = await mgr.getVersion();
  assert.equal(called, 0);
  assert.deepEqual(res.version, [2, 3000, 1099999999]);
  assert.equal(res.source, 'env');
  assert.equal(res.isLive, true);
});

test('live sw.js sends Service-Worker Sec-Fetch headers, caches within TTL, and reports snapshot', async () => {
  let swCalls = 0;
  let capturedHeaders = null;
  let clock = 1_700_000_000_000;
  const mgr = createWaVersionManager({
    ttlMs: 3600_000,
    nowFn: () => clock,
    fetchFn: async (url, init) => {
      if (url.includes('/sw.js')) {
        swCalls += 1;
        capturedHeaders = init?.headers || {};
        return {
          ok: true,
          text: async () => '{"client_revision":1056633114}',
        };
      }
      throw new Error('unexpected url');
    },
    bundledVersion: [2, 3000, 1000000001],
  });

  const first = await mgr.getVersion();
  assert.deepEqual(first.version, [2, 3000, 1056633114]);
  assert.equal(first.source, 'wa_web_sw');
  assert.equal(first.isLive, true);
  assert.equal(capturedHeaders['Sec-Fetch-Dest'], 'serviceworker');
  assert.equal(capturedHeaders['Service-Worker'], 'script');

  clock += 60_000;
  const second = await mgr.getVersion();
  assert.deepEqual(second.version, [2, 3000, 1056633114]);
  assert.equal(swCalls, 1);

  const snap = mgr.getSnapshot();
  assert.equal(snap.wa_version, '2.3000.1056633114');
  assert.equal(snap.wa_version_source, 'wa_web_sw');
});

test('fallback chain: sw.js -> wa_web_header -> baileys_wa_web -> baileys_github, rejecting legacy 2.2413.51', async () => {
  // 1. sw.js returns 400 with reporting-endpoints header -> uses wa_web_header directly
  const mgrSwHdr = createWaVersionManager({
    fetchFn: async (url) => {
      if (url.includes('/sw.js')) {
        return {
          ok: false,
          status: 400,
          headers: new Headers({
            'reporting-endpoints': 'default="https://web.whatsapp.com/err/?cv=1056633114&st=1"',
          }),
        };
      }
      throw new Error('should not call HEAD when sw response already has cv header');
    },
    bundledVersion: [2, 3000, 1000000001],
  });
  const r0 = await mgrSwHdr.getVersion();
  assert.deepEqual(r0.version, [2, 3000, 1056633114]);
  assert.equal(r0.source, 'wa_web_header');

  // 2. sw.js throws, HEAD web.whatsapp.com returns reporting-endpoints header
  const mgrHead = createWaVersionManager({
    fetchFn: async (url, init) => {
      if (url.includes('/sw.js')) throw new Error('sw reset');
      if (url === 'https://web.whatsapp.com/' && init?.method === 'HEAD') {
        return {
          ok: true,
          headers: new Headers({
            'reporting-endpoints': 'default="https://web.whatsapp.com/err/?cv=1056633222&st=1"',
          }),
        };
      }
      throw new Error('unknown');
    },
    bundledVersion: [2, 3000, 1000000001],
  });
  const r1 = await mgrHead.getVersion();
  assert.deepEqual(r1.version, [2, 3000, 1056633222]);
  assert.equal(r1.source, 'wa_web_header');

  // 3. both fetch URLs fail, fetchLatestWaWebVersion returns modern version
  const mgrBaileysWa = createWaVersionManager({
    fetchFn: async () => { throw new Error('blocked'); },
    fetchLatestWaWebVersionFn: async () => ({ version: [2, 3000, 1056633333], isLatest: true }),
    fetchLatestBaileysVersionFn: async () => ({ version: [2, 3000, 1043857760], isLatest: true }),
    bundledVersion: [2, 3000, 1000000001],
  });
  const r2 = await mgrBaileysWa.getVersion();
  assert.deepEqual(r2.version, [2, 3000, 1056633333]);
  assert.equal(r2.source, 'baileys_wa_web');

  // 4. obsolete [2, 2413, 51] from helper is rejected -> falls through to baileys_github
  const mgrRejectOld = createWaVersionManager({
    fetchFn: async () => { throw new Error('blocked'); },
    fetchLatestWaWebVersionFn: async () => ({ version: [2, 2413, 51], isLatest: true }),
    fetchLatestBaileysVersionFn: async () => ({ version: [2, 3000, 1043857760], isLatest: true }),
    bundledVersion: [2, 3000, 1000000001],
  });
  const r3 = await mgrRejectOld.getVersion();
  assert.deepEqual(r3.version, [2, 3000, 1043857760]);
  assert.equal(r3.source, 'baileys_github');
});

test('failed lookups return uncached fallback and retry live fetch on next call', async () => {
  let attempt = 0;
  const mgr = createWaVersionManager({
    fetchFn: async () => {
      attempt += 1;
      if (attempt <= 2) throw new Error('temporary network outage');
      return { ok: true, text: async () => '{"client_revision":1056633555}' };
    },
    fetchLatestWaWebVersionFn: async () => ({ version: [2, 3000, 1000000999], isLatest: false }),
    fetchLatestBaileysVersionFn: async () => ({ version: [2, 3000, 1000000999], isLatest: false }),
    bundledVersion: [2, 3000, 1000000001],
  });

  const failRes = await mgr.getVersion();
  assert.deepEqual(failRes.version, [2, 3000, 1000000001]);
  assert.equal(failRes.source, 'bundled_fallback');
  assert.equal(failRes.isLive, false);

  const okRes = await mgr.getVersion();
  assert.deepEqual(okRes.version, [2, 3000, 1056633555]);
  assert.equal(okRes.source, 'wa_web_sw');
  assert.equal(okRes.isLive, true);
});

test('single-flight deduplication prevents concurrent duplicate fetches', async () => {
  let swFetches = 0;
  const mgr = createWaVersionManager({
    fetchFn: async () => {
      swFetches += 1;
      await new Promise((r) => setTimeout(r, 25));
      return { ok: true, text: async () => '{"client_revision":1056633666}' };
    },
  });

  const results = await Promise.all([mgr.getVersion(), mgr.getVersion(), mgr.getVersion()]);
  assert.equal(swFetches, 1);
  for (const r of results) {
    assert.deepEqual(r.version, [2, 3000, 1056633666]);
  }
});

test('invalidateOn405 forces fresh fetch while obeying burst cooldown', async () => {
  let rev = 1056633700;
  let clock = 1_700_000_000_000;
  const mgr = createWaVersionManager({
    ttlMs: 3600_000,
    invalidationCooldownMs: 15_000,
    nowFn: () => clock,
    fetchFn: async (url) => {
      if (url.includes('/sw.js')) {
        rev += 1;
        return { ok: true, text: async () => `{"client_revision":${rev}}` };
      }
      throw new Error('skip');
    },
  });

  const first = await mgr.getVersion();
  assert.deepEqual(first.version, [2, 3000, 1056633701]);

  assert.equal(mgr.invalidateOn405(first.version), true);
  clock += 1000;
  assert.equal(mgr.invalidateOn405(first.version), false);

  const refreshed = await mgr.getVersion();
  assert.deepEqual(refreshed.version, [2, 3000, 1056633702]);
});

test('compute405BackoffMs scales smoothly up to 5-minute cap', () => {
  assert.equal(compute405BackoffMs(1, () => 0), 5000);
  assert.equal(compute405BackoffMs(2, () => 0), 12000);
  assert.equal(compute405BackoffMs(3, () => 0), 25000);
  assert.equal(compute405BackoffMs(4, () => 0), 45000);
  assert.equal(compute405BackoffMs(5, () => 0), 120000);
  assert.equal(compute405BackoffMs(6, () => 0), 300000);
  assert.equal(compute405BackoffMs(20, () => 0), 300000);
  const withJitter = compute405BackoffMs(1, () => 0.5);
  assert.ok(withJitter >= 5000 && withJitter <= 6500);
});
