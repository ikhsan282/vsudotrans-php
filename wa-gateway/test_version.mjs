import test from 'node:test';
import assert from 'node:assert/strict';
import {
  compute405BackoffMs,
  createWaVersionManager,
  extractClientRevisionFromSw,
  formatWaVersion,
  parseWaVersionString,
} from './wa_version.js';

test('parseWaVersionString & extractClientRevisionFromSw handle valid and invalid inputs', () => {
  assert.deepEqual(parseWaVersionString('2.3000.1043857760'), [2, 3000, 1043857760]);
  assert.deepEqual(parseWaVersionString('2, 3000, 1043857760'), [2, 3000, 1043857760]);
  assert.equal(parseWaVersionString(''), null);
  assert.equal(parseWaVersionString('2.3000'), null);
  assert.equal(parseWaVersionString('2.0.100'), null);

  assert.equal(formatWaVersion([2, 3000, 1043857760]), '2.3000.1043857760');
  assert.equal(formatWaVersion(null), '');

  assert.deepEqual(
    extractClientRevisionFromSw('foo({"client_revision":1045123456})'),
    [2, 3000, 1045123456]
  );
  assert.deepEqual(
    extractClientRevisionFromSw('\\"client_revision\\": 1045999999'),
    [2, 3000, 1045999999]
  );
  assert.equal(extractClientRevisionFromSw('no revision here'), null);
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

test('live sw.js succeeds, caches within TTL, and reports snapshot', async () => {
  let swCalls = 0;
  let clock = 1_700_000_000_000;
  const mgr = createWaVersionManager({
    ttlMs: 3600_000,
    nowFn: () => clock,
    fetchFn: async (url) => {
      if (url.includes('/sw.js')) {
        swCalls += 1;
        return {
          ok: true,
          text: async () => '{"client_revision":1044000111}',
        };
      }
      throw new Error('unexpected url');
    },
    bundledVersion: [2, 3000, 1000000001],
  });

  const first = await mgr.getVersion();
  assert.deepEqual(first.version, [2, 3000, 1044000111]);
  assert.equal(first.source, 'wa_web_sw');
  assert.equal(first.isLive, true);

  clock += 60_000;
  const second = await mgr.getVersion();
  assert.deepEqual(second.version, [2, 3000, 1044000111]);
  assert.equal(swCalls, 1);

  const snap = mgr.getSnapshot();
  assert.equal(snap.wa_version, '2.3000.1044000111');
  assert.equal(snap.wa_version_source, 'wa_web_sw');
});

test('fallback chain: sw.js -> check-update -> baileys_wa_web -> baileys_github', async () => {
  // 1. sw.js fails, check-update succeeds
  const mgrCheck = createWaVersionManager({
    fetchFn: async (url) => {
      if (url.includes('/sw.js')) throw new Error('sw reset');
      if (url.includes('/check-update')) {
        return { ok: true, json: async () => ({ currentVersion: '2.3000.1044000222' }) };
      }
      throw new Error('unknown');
    },
    bundledVersion: [2, 3000, 1000000001],
  });
  const r1 = await mgrCheck.getVersion();
  assert.deepEqual(r1.version, [2, 3000, 1044000222]);
  assert.equal(r1.source, 'wa_web_check_update');

  // 2. both fetch URLs fail, fetchLatestWaWebVersion succeeds with isLatest: true
  const mgrBaileysWa = createWaVersionManager({
    fetchFn: async () => { throw new Error('blocked'); },
    fetchLatestWaWebVersionFn: async () => ({ version: [2, 3000, 1044000333], isLatest: true }),
    fetchLatestBaileysVersionFn: async () => ({ version: [2, 3000, 1044000444], isLatest: true }),
    bundledVersion: [2, 3000, 1000000001],
  });
  const r2 = await mgrBaileysWa.getVersion();
  assert.deepEqual(r2.version, [2, 3000, 1044000333]);
  assert.equal(r2.source, 'baileys_wa_web');

  // 3. fetchLatestWaWebVersion returns isLatest: false -> skips to fetchLatestBaileysVersion
  const mgrBaileysGh = createWaVersionManager({
    fetchFn: async () => { throw new Error('blocked'); },
    fetchLatestWaWebVersionFn: async () => ({ version: [2, 3000, 1000000999], isLatest: false }),
    fetchLatestBaileysVersionFn: async () => ({ version: [2, 3000, 1044000444], isLatest: true }),
    bundledVersion: [2, 3000, 1000000001],
  });
  const r3 = await mgrBaileysGh.getVersion();
  assert.deepEqual(r3.version, [2, 3000, 1044000444]);
  assert.equal(r3.source, 'baileys_github');
});

test('failed lookups return uncached fallback and retry live fetch on next call', async () => {
  let attempt = 0;
  const mgr = createWaVersionManager({
    fetchFn: async () => {
      attempt += 1;
      if (attempt <= 2) throw new Error('temporary network outage');
      return { ok: true, text: async () => '{"client_revision":1044000555}' };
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
  assert.deepEqual(okRes.version, [2, 3000, 1044000555]);
  assert.equal(okRes.source, 'wa_web_sw');
  assert.equal(okRes.isLive, true);
});

test('single-flight deduplication prevents concurrent duplicate fetches', async () => {
  let swFetches = 0;
  const mgr = createWaVersionManager({
    fetchFn: async () => {
      swFetches += 1;
      await new Promise((r) => setTimeout(r, 25));
      return { ok: true, text: async () => '{"client_revision":1044000666}' };
    },
  });

  const results = await Promise.all([mgr.getVersion(), mgr.getVersion(), mgr.getVersion()]);
  assert.equal(swFetches, 1);
  for (const r of results) {
    assert.deepEqual(r.version, [2, 3000, 1044000666]);
  }
});

test('invalidateOn405 forces fresh fetch while obeying burst cooldown', async () => {
  let rev = 1044000700;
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
  assert.deepEqual(first.version, [2, 3000, 1044000701]);

  assert.equal(mgr.invalidateOn405(first.version), true);
  // Cooldown avoids redundant burst invalidations from 3 sessions failing simultaneously
  clock += 1000;
  assert.equal(mgr.invalidateOn405(first.version), false);

  const refreshed = await mgr.getVersion();
  assert.deepEqual(refreshed.version, [2, 3000, 1044000702]);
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
