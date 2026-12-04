(function (win) {
  'use strict';

  var waAudioCtx = null;

  function getWaAudioCtx() {
    var AC = win.AudioContext || win.webkitAudioContext;
    if (!AC) return null;
    if (!waAudioCtx || waAudioCtx.state === 'closed') {
      waAudioCtx = new AC();
    }
    return waAudioCtx;
  }

  function schedTone(ctx, startAt, freqFrom, freqTo, dur, wave, peakGain, harmonicGain) {
    var osc = ctx.createOscillator();
    var g = ctx.createGain();
    osc.type = wave || 'sine';
    osc.frequency.setValueAtTime(freqFrom, startAt);
    if (freqTo && freqTo !== freqFrom) {
      osc.frequency.exponentialRampToValueAtTime(freqTo, startAt + Math.min(dur * 0.65, 0.06));
    }
    g.gain.setValueAtTime(0.0001, startAt);
    g.gain.linearRampToValueAtTime(peakGain, startAt + 0.012);
    g.gain.exponentialRampToValueAtTime(0.0001, startAt + dur);
    osc.connect(g);
    g.connect(ctx.destination);
    osc.start(startAt);
    osc.stop(startAt + dur + 0.02);

    if (harmonicGain && harmonicGain > 0) {
      var o2 = ctx.createOscillator();
      var g2 = ctx.createGain();
      o2.type = 'sine';
      o2.frequency.setValueAtTime(freqFrom * 2, startAt);
      if (freqTo && freqTo !== freqFrom) {
        o2.frequency.exponentialRampToValueAtTime(freqTo * 2, startAt + Math.min(dur * 0.65, 0.06));
      }
      g2.gain.setValueAtTime(0.0001, startAt);
      g2.gain.linearRampToValueAtTime(peakGain * harmonicGain, startAt + 0.008);
      g2.gain.exponentialRampToValueAtTime(0.0001, startAt + (dur * 0.7));
      o2.connect(g2);
      g2.connect(ctx.destination);
      o2.start(startAt);
      o2.stop(startAt + dur + 0.02);
    }
  }

  /** Putar preset nada notifikasi WhatsApp Web & variasinya menggunakan Web Audio API. */
  win.vstPlayWaNotifSound = function (presetKey, volume) {
    var key = String(presetKey || 'wa_web');
    if (key === 'mute') return false;
    try {
      var ctx = getWaAudioCtx();
      if (!ctx) return false;
      var volNum = parseFloat(volume);
      var vol = isFinite(volNum) ? Math.max(0.2, Math.min(1, volNum)) : 0.7;
      var run = function () {
        var now = ctx.currentTime + 0.01;
        var v = 0.14 * vol;
        if (key === 'wa_pop') {
          schedTone(ctx, now, 620, 940, 0.14, 'sine', v * 1.15, 0.2);
        } else if (key === 'chime') {
          schedTone(ctx, now, 1046.5, 1046.5, 0.18, 'sine', v * 0.8, 0.25);
          schedTone(ctx, now + 0.065, 1318.5, 1318.5, 0.20, 'sine', v * 0.85, 0.25);
          schedTone(ctx, now + 0.13, 1568.0, 1568.0, 0.26, 'sine', v * 0.9, 0.2);
        } else if (key === 'ding_dong') {
          schedTone(ctx, now, 659.25, 659.25, 0.16, 'triangle', v * 0.9, 0.18);
          schedTone(ctx, now + 0.14, 523.25, 523.25, 0.30, 'sine', v * 1.0, 0.15);
        } else if (key === 'bell') {
          schedTone(ctx, now, 880, 880, 0.34, 'sine', v * 0.95, 0.38);
          schedTone(ctx, now + 0.02, 1318.5, 1318.5, 0.24, 'sine', v * 0.35, 0);
        } else if (key === 'marimba') {
          schedTone(ctx, now, 698.46, 698.46, 0.12, 'triangle', v * 0.95, 0.12);
          schedTone(ctx, now + 0.08, 880.00, 880.00, 0.12, 'triangle', v * 0.95, 0.12);
          schedTone(ctx, now + 0.16, 1046.50, 1046.50, 0.22, 'triangle', v * 1.0, 0.12);
        } else if (key === 'soft_ping') {
          schedTone(ctx, now, 1174.66, 1174.66, 0.24, 'sine', v * 0.9, 0.18);
        } else {
          // wa_web: dua ketuk lembut khas WhatsApp Web (G5 -> C6 hangat & bulat)
          schedTone(ctx, now, 783.99, 800, 0.095, 'sine', v * 0.85, 0.18);
          schedTone(ctx, now + 0.075, 1046.5, 1046.5, 0.23, 'sine', v * 1.05, 0.22);
        }
      };
      if (ctx.state === 'suspended' && typeof ctx.resume === 'function') {
        ctx.resume().then(run).catch(function () {});
      } else {
        run();
      }
      return true;
    } catch (e) {
      return false;
    }
  };
})(window);
