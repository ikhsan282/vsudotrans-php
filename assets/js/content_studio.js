/**
 * Studio Konten VSudoTrans — Canvas 2D Engine (1080x1920 Twibbon Reels & 1080x1350 Rekap IG)
 * Tanpa dependensi eksternal tambahan; seluruh logo dirender lewat Data URI lokal bebas CORS taint.
 */
(function () {
  'use strict';

  const cfg = window.VST_CONTENT_STUDIO || {};
  const cid = String(cfg.company_id || 1);
  const STORAGE_KEY = 'vst_content_studio_v1_' + cid;

  const TWIBBON_PRESETS = {
    open_trip: {
      label: 'Open Trip',
      subLabel: 'Harga & Jadwal',
      scrimTheme: 'ocean',
      position: 'top',
      hasBotScrim: false,
      scriptTop: 'Open Trip',
      headline: 'PULAU PARI',
      subMode: 'price',
      metaText: '2 HARI 1 MALAM',
      priceText: 'CUMA 400K',
      priceUnit: '/ orang',
      subCaption: 'Start Pelabuhan Kali Adem, Muara Angke',
      botTag: '',
    },
    private_trip: {
      label: 'Private & Gathering',
      subLabel: 'Fleksibel Tanggal',
      scrimTheme: 'ocean',
      position: 'top',
      hasBotScrim: false,
      scriptTop: 'Private Trip & Gathering',
      headline: 'PULAU PARI',
      subMode: 'price',
      metaText: 'BEBAS PILIH TANGGAL',
      priceText: 'MULAI 390K',
      priceUnit: '/ orang',
      subCaption: 'Free GoPro Underwater • Private Homestay AC',
      botTag: '',
    },
    english: {
      label: 'International / English',
      subLabel: 'Wisatawan Asing',
      scrimTheme: 'ocean',
      position: 'top',
      hasBotScrim: false,
      scriptTop: 'Jakarta Island Escape',
      headline: 'PULAU PARI',
      subMode: 'price',
      metaText: 'THOUSAND ISLANDS • 2D1N',
      priceText: 'FROM IDR 390K',
      priceUnit: '/ pax',
      subCaption: 'Snorkeling • GoPro Underwater • Private Boat Available',
      botTag: '',
    },
    travel: {
      label: 'Travel Antar Kota',
      subLabel: '24 Jam Door to Door',
      scrimTheme: 'red',
      position: 'top',
      hasBotScrim: true,
      scriptTop: '24 Jam Door to Door',
      headline: 'TRAVEL\nANTAR KOTA',
      subMode: 'pill',
      metaText: 'JABODETABEK ⇄ JAWA BARAT',
      priceText: '',
      priceUnit: '',
      subCaption: 'Bandung • Cirebon • Garut • Subang • Majalengka • Tasik',
      botTag: 'JEMPUT DEPAN RUMAH • WA ' + (cfg.brand_wa || '0822-2322-6007'),
    },
  };

  const SCRIM_THEMES = {
    ocean: {
      name: 'Ocean Dark',
      c0: 'rgba(6,24,34,0.84)',
      c1: 'rgba(6,24,34,0.62)',
      c2: 'rgba(6,24,34,0)',
      bot: 'rgba(6,24,34,0.72)',
      previewBg: '#0c4a6e',
    },
    red: {
      name: 'Crimson',
      c0: 'rgba(74,21,20,0.92)',
      c1: 'rgba(125,43,39,0.72)',
      c2: 'rgba(125,43,39,0)',
      bot: 'rgba(15,23,42,0.72)',
      previewBg: '#1e293b',
    },
    emerald: {
      name: 'Emerald',
      c0: 'rgba(6,44,34,0.90)',
      c1: 'rgba(6,78,59,0.68)',
      c2: 'rgba(6,78,59,0)',
      bot: 'rgba(6,44,34,0.72)',
      previewBg: '#064e3b',
    },
    midnight: {
      name: 'Midnight',
      c0: 'rgba(15,23,42,0.92)',
      c1: 'rgba(30,41,59,0.70)',
      c2: 'rgba(15,23,42,0)',
      bot: 'rgba(15,23,42,0.75)',
      previewBg: '#0f172a',
    },
  };

  function defaultState() {
    const brandName = cfg.brand_name || 'MAURA TRANS MANDIRI';
    const handle = cfg.brand_handle || 'mauratransmandiri';
    const website = cfg.brand_website || 'mauratransmandiri.com';
    const baseSub = brandName.includes('LIZ')
      ? 'Travel • Rental Armada • Pariwisata'
      : 'Open Trip • Private Trip • Travel 24 Jam';
    const shortBrand = brandName.split(' ')[0] || 'KAMI';

    return {
      mode: 'twibbon', // 'twibbon' | 'rekap'
      twPreset: 'open_trip',
      tw: {
        scrimTheme: 'ocean',
        position: 'top',
        hasBotScrim: false,
        logoMode: 'white', // 'white' | 'original' | 'hide'
        watermark: handle,
        scriptTop: TWIBBON_PRESETS.open_trip.scriptTop,
        headline: TWIBBON_PRESETS.open_trip.headline,
        subMode: TWIBBON_PRESETS.open_trip.subMode,
        metaText: TWIBBON_PRESETS.open_trip.metaText,
        priceText: TWIBBON_PRESETS.open_trip.priceText,
        priceUnit: TWIBBON_PRESETS.open_trip.priceUnit,
        subCaption: TWIBBON_PRESETS.open_trip.subCaption,
        botTag: TWIBBON_PRESETS.open_trip.botTag,
        pillColor: cfg.brand_color || '#9E3F3B',
        focusY: 50,
        zoom: 100,
      },
      rk: {
        layout: 'opsi_a', // 'opsi_a' | 'opsi_b'
        bigNum: '120+',
        unitWord: 'Peserta',
        weekBadge: 'MINGGU LALU',
        eyebrow: 'REKAP TRIP MINGGU LALU',
        tripSub: 'OPEN & PRIVATE TRIP ' + shortBrand,
        locationTag: 'Pulau Pari • Kepulauan Seribu',
        footerName: brandName,
        footerSub: baseSub,
        footerCta: 'Ada kamu di sini? Yuk, absen!',
        footerSocial: '@' + handle + (website ? ' • ' + website : ''),
        brandColor: cfg.brand_color || '#9E3F3B',
        focusY: [55, 50, 50, 50, 50],
      },
      sc: {
        badge: 'JADWAL OPEN TRIP',
        scriptTop: 'Open Trip & Private',
        title: 'PULAU PARI',
        duration: '2 HARI 1 MALAM',
        priceLine: 'MULAI 400K / ORANG',
        rowsText: [
          '05–06 Des 2026 | Rp 420K | Sisa 48 seat',
          '12–13 Des 2026 | Rp 420K | Sisa 50 seat',
          '19–20 Des 2026 | Rp 420K | Sisa 50 seat',
          '26–27 Des 2026 | Rp 420K | Sisa 50 seat',
        ].join('\n'),
        meetingPoint: 'Pelabuhan Kali Adem, Muara Angke',
        facilities: 'Kapal PP • Homestay AC • Snorkeling • Makan 3x • GoPro',
        footerCta: 'Booking Seat Sekarang • WA ' + (cfg.brand_wa || '0822-2322-6007'),
        footerSocial: '@' + handle + (website ? ' • ' + website : ''),
        brandColor: cfg.brand_color || '#9E3F3B',
        focusY: 55,
      },
    };
  }

  function loadState() {
    const def = defaultState();
    try {
      const raw = localStorage.getItem(STORAGE_KEY);
      if (!raw) return def;
      const saved = JSON.parse(raw);
      const validMode = ['twibbon', 'rekap', 'schedule'].includes(saved.mode) ? saved.mode : 'twibbon';
      return {
        mode: validMode,
        twPreset: saved.twPreset || def.twPreset,
        tw: Object.assign({}, def.tw, saved.tw || {}),
        rk: Object.assign({}, def.rk, saved.rk || {}, {
          focusY: Array.isArray(saved.rk?.focusY) && saved.rk.focusY.length === 5 ? saved.rk.focusY : def.rk.focusY,
        }),
        sc: Object.assign({}, def.sc, saved.sc || {}),
      };
    } catch (e) {
      return def;
    }
  }

  const state = loadState();
  function saveState() {
    try {
      localStorage.setItem(STORAGE_KEY, JSON.stringify(state));
    } catch (e) {}
  }

  // Runtime images (tidak disimpan ke localStorage)
  let logoImg = null;
  let logoWhiteCanvas = null;
  let twBgImg = null;
  let scBgImg = null;
  const rkImgs = [null, null, null, null, null]; // [hero, g1, g2, g3, g4]
  let toursCache = [];
  let dbPresetsCache = [];
  let captionDirty = false;

  const canvas = document.getElementById('csCanvas');
  if (!canvas) return;
  const ctx = canvas.getContext('2d');

  function makeWhiteLogo(img) {
    if (!img || !img.naturalWidth) return null;
    const c = document.createElement('canvas');
    c.width = img.naturalWidth;
    c.height = img.naturalHeight;
    const g = c.getContext('2d');
    g.drawImage(img, 0, 0);
    g.globalCompositeOperation = 'source-in';
    g.fillStyle = '#ffffff';
    g.fillRect(0, 0, c.width, c.height);
    return c;
  }

  function loadLogoDataUri() {
    const uri = cfg.logo_data_uri || '';
    if (!uri) return Promise.resolve();
    return new Promise((resolve) => {
      const img = new Image();
      img.onload = () => {
        logoImg = img;
        logoWhiteCanvas = makeWhiteLogo(img);
        resolve();
      };
      img.onerror = () => resolve();
      img.src = uri;
    });
  }

  function readImageFile(file) {
    return new Promise((resolve, reject) => {
      const reader = new FileReader();
      reader.onload = () => {
        const img = new Image();
        img.onload = () => resolve({ img, dataUrl: String(reader.result || '') });
        img.onerror = () => reject(new Error('Gagal memuat gambar'));
        img.src = String(reader.result || '');
      };
      reader.onerror = () => reject(new Error('Gagal membaca file'));
      reader.readAsDataURL(file);
    });
  }

  function hexToRgb(hex) {
    const m = /^#?([0-9a-f]{6})$/i.exec(String(hex || '').trim());
    if (!m) return { r: 158, g: 63, b: 59 };
    const n = parseInt(m[1], 16);
    return { r: (n >> 16) & 255, g: (n >> 8) & 255, b: n & 255 };
  }

  function shadeHex(hex, pct) {
    const { r, g, b } = hexToRgb(hex);
    const adj = (v) => Math.max(0, Math.min(255, Math.round(v + (pct / 100) * 255)));
    return `rgb(${adj(r)}, ${adj(g)}, ${adj(b)})`;
  }

  function roundRectPath(c, x, y, w, h, r) {
    const rad = Math.min(r, w / 2, h / 2);
    c.beginPath();
    c.moveTo(x + rad, y);
    c.arcTo(x + w, y, x + w, y + h, rad);
    c.arcTo(x + w, y + h, x, y + h, rad);
    c.arcTo(x, y + h, x, y, rad);
    c.arcTo(x, y, x + w, y, rad);
    c.closePath();
  }

  function drawCoverImage(c, img, x, y, w, h, focusY = 50, zoom = 100, radius = 0) {
    c.save();
    if (radius > 0) {
      roundRectPath(c, x, y, w, h, radius);
      c.clip();
    } else {
      c.beginPath();
      c.rect(x, y, w, h);
      c.clip();
    }
    const scaleFactor = Math.max(100, zoom) / 100;
    const imgRatio = img.naturalWidth / img.naturalHeight;
    const boxRatio = w / h;
    let drawW, drawH;
    if (imgRatio > boxRatio) {
      drawH = h * scaleFactor;
      drawW = drawH * imgRatio;
    } else {
      drawW = w * scaleFactor;
      drawH = drawW / imgRatio;
    }
    const dx = x + (w - drawW) / 2;
    const dy = y + (h - drawH) * (Math.max(0, Math.min(100, focusY)) / 100);
    c.drawImage(img, dx, dy, drawW, drawH);
    c.restore();
  }

  function drawPlaceholderSlot(c, x, y, w, h, label, radius = 0, dark = false) {
    c.save();
    if (radius > 0) {
      roundRectPath(c, x, y, w, h, radius);
      c.clip();
    }
    const grad = c.createLinearGradient(x, y, x + w, y + h);
    if (dark) {
      grad.addColorStop(0, '#075985');
      grad.addColorStop(0.55, '#0284c7');
      grad.addColorStop(1, '#0f766e');
    } else {
      grad.addColorStop(0, '#cbd5e1');
      grad.addColorStop(1, '#e2e8f0');
    }
    c.fillStyle = grad;
    c.fillRect(x, y, w, h);

    // Subtle beach/wave curve inside hero placeholder
    if (dark) {
      c.fillStyle = 'rgba(255,255,255,0.08)';
      c.beginPath();
      c.arc(x + w * 0.78, y + h * 0.85, w * 0.36, 0, Math.PI * 2);
      c.fill();
    }

    c.fillStyle = dark ? 'rgba(255,255,255,0.68)' : 'rgba(51,65,85,0.65)';
    c.font = '600 22px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    c.textAlign = 'center';
    c.textBaseline = 'middle';
    c.fillText(label, x + w / 2, y + h / 2);
    c.restore();
  }

  function drawSpacedText(c, text, cx, y, spacing) {
    const chars = [...String(text || '')];
    if (!chars.length) return;
    const widths = chars.map((ch) => c.measureText(ch).width);
    const total = widths.reduce((a, b) => a + b, 0) + spacing * Math.max(0, chars.length - 1);
    let x = cx - total / 2;
    c.textAlign = 'left';
    for (let i = 0; i < chars.length; i++) {
      c.fillText(chars[i], x, y);
      x += widths[i] + spacing;
    }
  }

  function measureSpacedText(c, text, spacing) {
    const chars = [...String(text || '')];
    if (!chars.length) return 0;
    return chars.reduce((s, ch) => s + c.measureText(ch).width, 0) + spacing * Math.max(0, chars.length - 1);
  }

  function drawLogoContain(c, imgObj, x, y, maxW, maxH) {
    if (!imgObj) return;
    const iw = imgObj.width || imgObj.naturalWidth;
    const ih = imgObj.height || imgObj.naturalHeight;
    if (!iw || !ih) return;
    const ratio = Math.min(maxW / iw, maxH / ih);
    const dw = iw * ratio;
    const dh = ih * ratio;
    c.drawImage(imgObj, x + (maxW - dw) / 2, y + (maxH - dh) / 2, dw, dh);
  }

  // =========================================================================
  // RENDERER 1: TWIBBON REELS / TIKTOK (1080 x 1920)
  // =========================================================================
  function renderTwibbon(opts = {}) {
    const W = 1080, H = 1920;
    canvas.width = W;
    canvas.height = H;
    ctx.clearRect(0, 0, W, H);

    const tw = state.tw;
    const th = SCRIM_THEMES[tw.scrimTheme] || SCRIM_THEMES.ocean;
    const transparentExport = Boolean(opts.transparentOnly);

    if (!transparentExport) {
      if (twBgImg) {
        drawCoverImage(ctx, twBgImg, 0, 0, W, H, tw.focusY, tw.zoom);
      } else if (opts.previewBgFill) {
        const bg = ctx.createLinearGradient(0, 0, 0, H);
        bg.addColorStop(0, th.previewBg);
        bg.addColorStop(1, '#091826');
        ctx.fillStyle = bg;
        ctx.fillRect(0, 0, W, H);
      }
    }

    // Top scrim gradient (820px v2-atas)
    const topGrad = ctx.createLinearGradient(0, 0, 0, 820);
    topGrad.addColorStop(0, th.c0);
    topGrad.addColorStop(0.52, th.c1);
    topGrad.addColorStop(1, th.c2);
    ctx.fillStyle = topGrad;
    ctx.fillRect(0, 0, W, 820);

    // Optional bottom scrim
    if (tw.hasBotScrim || tw.botTag.trim() !== '') {
      const botGrad = ctx.createLinearGradient(0, H - 360, 0, H);
      botGrad.addColorStop(0, 'rgba(15,23,42,0)');
      botGrad.addColorStop(1, th.bot);
      ctx.fillStyle = botGrad;
      ctx.fillRect(0, H - 360, W, 360);
    }

    let y = tw.position === 'center' ? 560 : 225;

    // 1. Watermark logo + spaced lowercase handle
    const wmText = String(tw.watermark || '').trim().toLowerCase();
    const useLogo = tw.logoMode !== 'hide' && (tw.logoMode === 'white' ? logoWhiteCanvas : logoImg);
    if (wmText !== '' || useLogo) {
      ctx.save();
      ctx.font = '600 22px "Plus Jakarta Sans", "Segoe UI", sans-serif';
      const txtW = wmText ? measureSpacedText(ctx, wmText, 5) : 0;
      const logoSize = useLogo ? 34 : 0;
      const gap = useLogo && wmText ? 12 : 0;
      const totalW = logoSize + gap + txtW;
      const startX = (W - totalW) / 2;

      ctx.shadowColor = 'rgba(0,0,0,0.45)';
      ctx.shadowBlur = 10;
      ctx.shadowOffsetY = 2;
      ctx.globalAlpha = 0.95;

      if (useLogo) {
        drawLogoContain(ctx, useLogo, startX, y, 34, 34);
      }
      if (wmText) {
        ctx.fillStyle = '#ffffff';
        ctx.textBaseline = 'middle';
        let cx = startX + logoSize + gap;
        ctx.textAlign = 'left';
        for (const ch of [...wmText]) {
          ctx.fillText(ch, cx, y + 17);
          cx += ctx.measureText(ch).width + 5;
        }
      }
      ctx.restore();
      y += 48;
    }

    // 2. Script top (Great Vibes gold)
    const scriptStr = String(tw.scriptTop || '').trim();
    if (scriptStr !== '') {
      ctx.save();
      ctx.font = '76px "Great Vibes", "Cormorant Garamond", cursive';
      ctx.fillStyle = '#fde68a';
      ctx.textAlign = 'center';
      ctx.textBaseline = 'top';
      ctx.shadowColor = 'rgba(0,0,0,0.45)';
      ctx.shadowBlur = 18;
      ctx.shadowOffsetY = 4;
      ctx.fillText(scriptStr, W / 2, y);
      ctx.restore();
      y += 80;
    }

    // 3. Headline (Playfair Display bold uppercase, max 2+ lines)
    const lines = String(tw.headline || '').split(/\r?\n/).map((s) => s.trim().toUpperCase()).filter(Boolean);
    if (lines.length) {
      const fSize = lines.length > 1 ? 102 : 126;
      const lineH = Math.round(fSize * 0.98);
      ctx.save();
      ctx.font = `800 ${fSize}px "Playfair Display", Georgia, serif`;
      ctx.fillStyle = '#ffffff';
      ctx.textAlign = 'center';
      ctx.textBaseline = 'top';
      ctx.shadowColor = 'rgba(0,0,0,0.5)';
      ctx.shadowBlur = 26;
      ctx.shadowOffsetY = 6;
      lines.forEach((ln, idx) => {
        ctx.fillText(ln, W / 2, y + idx * lineH, W - 120);
      });
      ctx.restore();
      y += lines.length * lineH + 14;
    }

    // 4. Meta Row OR Pill Badge
    const metaStr = String(tw.metaText || '').trim().toUpperCase();
    if (tw.subMode === 'pill') {
      if (metaStr !== '') {
        ctx.save();
        ctx.font = '800 30px "Plus Jakarta Sans", "Segoe UI", sans-serif';
        const twWidth = measureSpacedText(ctx, metaStr, 1.8);
        const pillW = Math.min(W - 100, twWidth + 68);
        const pillH = 62;
        const px = (W - pillW) / 2;

        ctx.shadowColor = 'rgba(0,0,0,0.32)';
        ctx.shadowBlur = 24;
        ctx.shadowOffsetY = 8;
        ctx.fillStyle = tw.pillColor || '#9E3F3B';
        roundRectPath(ctx, px, y, pillW, pillH, 999);
        ctx.fill();

        ctx.shadowColor = 'transparent';
        ctx.lineWidth = 2.5;
        ctx.strokeStyle = '#ffffff';
        ctx.stroke();

        ctx.fillStyle = '#ffffff';
        ctx.textBaseline = 'middle';
        drawSpacedText(ctx, metaStr, W / 2, y + pillH / 2 + 1, 1.8);
        ctx.restore();
        y += pillH + 18;
      }
    } else {
      if (metaStr !== '') {
        ctx.save();
        ctx.font = '700 28px "Plus Jakarta Sans", "Segoe UI", sans-serif';
        const mw = measureSpacedText(ctx, metaStr, 4);
        const lineW = 110;
        const midY = y + 18;
        ctx.fillStyle = '#f8fafc';
        ctx.shadowColor = 'rgba(0,0,0,0.45)';
        ctx.shadowBlur = 10;
        ctx.shadowOffsetY = 2;
        ctx.textBaseline = 'middle';
        drawSpacedText(ctx, metaStr, W / 2, midY, 4);

        ctx.shadowColor = 'transparent';
        ctx.fillStyle = 'rgba(255,255,255,0.68)';
        const leftEnd = W / 2 - mw / 2 - 20;
        const rightStart = W / 2 + mw / 2 + 20;
        if (leftEnd - lineW > 40) ctx.fillRect(leftEnd - lineW, midY - 1, lineW, 2);
        if (rightStart + lineW < W - 40) ctx.fillRect(rightStart, midY - 1, lineW, 2);
        ctx.restore();
        y += 46;
      }

      // Price Line (Cormorant Garamond gold + white italic unit)
      const pText = String(tw.priceText || '').trim();
      const pUnit = String(tw.priceUnit || '').trim();
      if (pText !== '' || pUnit !== '') {
        ctx.save();
        ctx.font = '700 66px "Cormorant Garamond", Georgia, serif';
        const w1 = pText ? ctx.measureText(pText + ' ').width : 0;
        ctx.font = 'italic 700 38px "Cormorant Garamond", Georgia, serif';
        const w2 = pUnit ? ctx.measureText(pUnit).width : 0;
        const tot = w1 + w2;
        let px = (W - tot) / 2;

        ctx.textBaseline = 'alphabetic';
        ctx.textAlign = 'left';
        ctx.shadowColor = 'rgba(0,0,0,0.55)';
        ctx.shadowBlur = 18;
        ctx.shadowOffsetY = 4;
        const baseLine = y + 54;

        if (pText) {
          ctx.font = '700 66px "Cormorant Garamond", Georgia, serif';
          ctx.fillStyle = '#fde68a';
          ctx.fillText(pText + ' ', px, baseLine);
          px += w1;
        }
        if (pUnit) {
          ctx.font = 'italic 700 38px "Cormorant Garamond", Georgia, serif';
          ctx.fillStyle = '#ffffff';
          ctx.fillText(pUnit, px, baseLine - 4);
        }
        ctx.restore();
        y += 86;
      }
    }

    // 5. Sub-caption
    const capStr = String(tw.subCaption || '').trim();
    if (capStr !== '') {
      ctx.save();
      ctx.font = '600 24px "Plus Jakarta Sans", "Segoe UI", sans-serif';
      ctx.fillStyle = '#f1f5f9';
      ctx.textAlign = 'center';
      ctx.textBaseline = 'top';
      ctx.shadowColor = 'rgba(0,0,0,0.6)';
      ctx.shadowBlur = 12;
      ctx.shadowOffsetY = 2;
      ctx.fillText(capStr, W / 2, y, W - 120);
      ctx.restore();
    }

    // 6. Optional Bottom Tag (Reels safe bottom: 300px)
    const botStr = String(tw.botTag || '').trim().toUpperCase();
    if (botStr !== '') {
      ctx.save();
      ctx.font = '700 22px "Plus Jakarta Sans", "Segoe UI", sans-serif';
      ctx.fillStyle = 'rgba(255,255,255,0.92)';
      ctx.textBaseline = 'middle';
      ctx.shadowColor = 'rgba(0,0,0,0.65)';
      ctx.shadowBlur = 12;
      ctx.shadowOffsetY = 2;
      drawSpacedText(ctx, botStr, W / 2, H - 300, 3.5);
      ctx.restore();
    }
  }

  // =========================================================================
  // RENDERER 2A: REKAP ROMBONGAN IG OPSI A — FULL BLEED + GRID 4 (1080 x 1350)
  // =========================================================================
  function renderRekapOpsiA() {
    const W = 1080, H = 1350;
    canvas.width = W;
    canvas.height = H;
    const rk = state.rk;
    const brandHex = rk.brandColor || '#9E3F3B';

    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, W, H);

    // 1. Hero Top (0..668)
    const heroH = 668;
    if (rkImgs[0]) {
      drawCoverImage(ctx, rkImgs[0], 0, 0, W, heroH, rk.focusY[0]);
    } else {
      drawPlaceholderSlot(ctx, 0, 0, W, heroH, 'Upload Foto Utama (Hero Pantai / Armada)', 0, true);
    }

    // Sky fade gradient
    const sky = ctx.createLinearGradient(0, 0, 0, heroH);
    sky.addColorStop(0, 'rgba(7,34,54,0.82)');
    sky.addColorStop(0.48, 'rgba(9,45,70,0.52)');
    sky.addColorStop(0.82, 'rgba(9,45,70,0.06)');
    sky.addColorStop(1, 'rgba(0,0,0,0)');
    ctx.fillStyle = sky;
    ctx.fillRect(0, 0, W, heroH);

    // Top Bar: Logo + Watermark left | Yellow Week Pill right
    const padX = 52;
    let cursorY = 42;
    ctx.save();
    if (logoWhiteCanvas) {
      drawLogoContain(ctx, logoWhiteCanvas, padX, cursorY + 4, 28, 28);
    }
    const wmHandle = (cfg.brand_handle || 'mauratransmandiri').toLowerCase();
    ctx.font = '700 18px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillStyle = 'rgba(255,255,255,0.92)';
    ctx.textBaseline = 'middle';
    let lx = padX + (logoWhiteCanvas ? 38 : 0);
    ctx.textAlign = 'left';
    for (const ch of [...wmHandle]) {
      ctx.fillText(ch, lx, cursorY + 18);
      lx += ctx.measureText(ch).width + 3.2;
    }

    const badgeTxt = String(rk.weekBadge || '').trim().toUpperCase();
    if (badgeTxt) {
      ctx.font = '900 20px "Plus Jakarta Sans", "Segoe UI", sans-serif';
      const bw = measureSpacedText(ctx, badgeTxt, 2) + 48;
      const bh = 44;
      const bx = W - padX - bw;
      ctx.shadowColor = 'rgba(0,0,0,0.28)';
      ctx.shadowBlur = 20;
      ctx.shadowOffsetY = 8;
      ctx.fillStyle = '#fde68a';
      roundRectPath(ctx, bx, cursorY - 2, bw, bh, 999);
      ctx.fill();
      ctx.shadowColor = 'transparent';
      ctx.fillStyle = '#681e1b';
      drawSpacedText(ctx, badgeTxt, bx + bw / 2, cursorY + bh / 2 - 1, 2);
    }
    ctx.restore();

    // Big Number + Peserta Italic
    cursorY = 98;
    ctx.save();
    ctx.font = '900 158px "Playfair Display", Georgia, serif';
    ctx.fillStyle = '#fde68a';
    ctx.textAlign = 'left';
    ctx.textBaseline = 'top';
    ctx.shadowColor = 'rgba(0,0,0,0.45)';
    ctx.shadowBlur = 28;
    ctx.shadowOffsetY = 8;
    const numStr = String(rk.bigNum || '120+');
    ctx.fillText(numStr, padX, cursorY);
    const numW = ctx.measureText(numStr).width;

    ctx.font = 'italic 700 58px "Cormorant Garamond", Georgia, serif';
    ctx.fillStyle = '#ffffff';
    ctx.shadowBlur = 16;
    ctx.shadowOffsetY = 4;
    ctx.fillText(String(rk.unitWord || 'Peserta'), padX + numW + 18, cursorY + 76);

    // Trip sub
    const tripStr = String(rk.tripSub || '').trim().toUpperCase();
    if (tripStr) {
      ctx.font = '800 30px "Plus Jakarta Sans", "Segoe UI", sans-serif';
      ctx.fillStyle = '#ffffff';
      let sx = padX;
      for (const ch of [...tripStr]) {
        ctx.fillText(ch, sx, cursorY + 154);
        sx += ctx.measureText(ch).width + 2.4;
      }
    }
    ctx.restore();

    // Location tag bottom-right of hero
    const locStr = String(rk.locationTag || '').trim();
    if (locStr) {
      ctx.save();
      ctx.font = '700 16px "Plus Jakarta Sans", "Segoe UI", sans-serif';
      const lw = measureSpacedText(ctx, locStr, 1.2) + 32;
      const lh = 36;
      const lxPos = W - 24 - lw;
      const lyPos = heroH - 16 - lh;
      ctx.fillStyle = 'rgba(15,23,42,0.62)';
      roundRectPath(ctx, lxPos, lyPos, lw, lh, 999);
      ctx.fill();
      ctx.lineWidth = 1;
      ctx.strokeStyle = 'rgba(255,255,255,0.25)';
      ctx.stroke();
      ctx.fillStyle = '#f8fafc';
      ctx.textBaseline = 'middle';
      drawSpacedText(ctx, locStr, lxPos + lw / 2, lyPos + lh / 2, 1.2);
      ctx.restore();
    }

    // 2. 2x2 Photo Grid (668..1240, white 6px gaps)
    const gap = 6;
    const cellW = (W - gap) / 2;
    const cellH = (572 - gap * 3) / 2;
    const coords = [
      [0, heroH + gap],
      [cellW + gap, heroH + gap],
      [0, heroH + gap * 2 + cellH],
      [cellW + gap, heroH + gap * 2 + cellH],
    ];
    coords.forEach(([cx, cy], idx) => {
      const slotIdx = idx + 1;
      if (rkImgs[slotIdx]) {
        drawCoverImage(ctx, rkImgs[slotIdx], cx, cy, cellW, cellH, rk.focusY[slotIdx]);
      } else {
        drawPlaceholderSlot(ctx, cx, cy, cellW, cellH, `Foto ${slotIdx}`, 0, false);
      }
    });

    // 3. Footer Bar (1240..1350 = 110px)
    const footY = 1240;
    const footH = 110;
    const fGrad = ctx.createLinearGradient(0, footY, W, footY);
    fGrad.addColorStop(0, shadeHex(brandHex, -6));
    fGrad.addColorStop(0.55, brandHex);
    fGrad.addColorStop(1, shadeHex(brandHex, 6));
    ctx.fillStyle = fGrad;
    ctx.fillRect(0, footY, W, footH);

    ctx.save();
    let fx = 44;
    if (logoWhiteCanvas) {
      drawLogoContain(ctx, logoWhiteCanvas, fx, footY + (footH - 48) / 2, 48, 48);
      fx += 66;
    }
    ctx.textAlign = 'left';
    ctx.textBaseline = 'top';
    ctx.fillStyle = '#ffffff';
    ctx.font = '800 21px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillText(String(rk.footerName || ''), fx, footY + 30);
    ctx.fillStyle = 'rgba(255,255,255,0.86)';
    ctx.font = '500 15px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillText(String(rk.footerSub || ''), fx, footY + 60);

    ctx.textAlign = 'right';
    ctx.fillStyle = '#fde68a';
    ctx.font = '800 23px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillText(String(rk.footerCta || ''), W - 44, footY + 28);
    ctx.fillStyle = '#ffffff';
    ctx.font = '600 16px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillText(String(rk.footerSocial || ''), W - 44, footY + 61);
    ctx.restore();
  }

  // =========================================================================
  // RENDERER 2B: REKAP ROMBONGAN IG OPSI B — EDITORIAL COLLAGE (1080 x 1350)
  // =========================================================================
  function renderRekapOpsiB() {
    const W = 1080, H = 1350;
    canvas.width = W;
    canvas.height = H;
    const rk = state.rk;
    const brandHex = rk.brandColor || '#9E3F3B';
    const rgb = hexToRgb(brandHex);

    ctx.fillStyle = '#FAF7F2';
    ctx.fillRect(0, 0, W, H);

    const padX = 48;
    const innerW = W - padX * 2;
    const topY = 42;

    // Header left: dot + eyebrow
    ctx.save();
    ctx.fillStyle = brandHex;
    ctx.beginPath();
    ctx.arc(padX + 5, topY + 9, 4.5, 0, Math.PI * 2);
    ctx.fill();

    ctx.font = '800 17px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.textBaseline = 'middle';
    ctx.textAlign = 'left';
    let ex = padX + 19;
    for (const ch of [...String(rk.eyebrow || '').toUpperCase()]) {
      ctx.fillText(ch, ex, topY + 10);
      ex += ctx.measureText(ch).width + 3;
    }

    // Stat line
    const statY = topY + 34;
    ctx.font = '900 120px "Playfair Display", Georgia, serif';
    ctx.fillStyle = brandHex;
    ctx.textBaseline = 'top';
    const numStr = String(rk.bigNum || '120+');
    ctx.fillText(numStr, padX, statY);
    const numW = ctx.measureText(numStr).width;

    ctx.font = 'italic 700 50px "Cormorant Garamond", Georgia, serif';
    ctx.fillStyle = '#1e293b';
    ctx.fillText(String(rk.unitWord || 'Peserta'), padX + numW + 16, statY + 26);

    ctx.font = '700 21px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillStyle = '#64748b';
    ctx.fillText(String(rk.tripSub || ''), padX + numW + 16, statY + 84, 500);

    // Header right: Original Logo + Pill
    if (logoImg) {
      drawLogoContain(ctx, logoImg, W - padX - 180, topY, 180, 76);
    }
    const pillTxt = String(rk.weekBadge || '').trim().toUpperCase();
    if (pillTxt) {
      ctx.font = '800 15px "Plus Jakarta Sans", "Segoe UI", sans-serif';
      const pw = measureSpacedText(ctx, pillTxt, 2) + 36;
      const ph = 36;
      const px = W - padX - pw;
      const py = topY + 92;
      ctx.fillStyle = '#f1e8df';
      roundRectPath(ctx, px, py, pw, ph, 999);
      ctx.fill();
      ctx.strokeStyle = `rgba(${rgb.r},${rgb.g},${rgb.b},0.24)`;
      ctx.lineWidth = 1;
      ctx.stroke();
      ctx.fillStyle = shadeHex(brandHex, -10);
      ctx.textBaseline = 'middle';
      drawSpacedText(ctx, pillTxt, px + pw / 2, py + ph / 2 + 1, 2);
    }

    // Divider
    const divY = 212;
    ctx.fillStyle = `rgba(${rgb.r},${rgb.g},${rgb.b},0.16)`;
    ctx.fillRect(padX, divY, innerW, 2);
    ctx.restore();

    // Mosaic Hero Card (508px)
    const heroY = 234;
    const heroH = 500;
    if (rkImgs[0]) {
      drawCoverImage(ctx, rkImgs[0], padX, heroY, innerW, heroH, rk.focusY[0], 100, 18);
    } else {
      drawPlaceholderSlot(ctx, padX, heroY, innerW, heroH, 'Upload Foto Utama (Hero)', 18, true);
    }

    // Hero Chip bottom-left
    const locStr = String(rk.locationTag || '').trim();
    if (locStr) {
      ctx.save();
      ctx.font = '800 17px "Plus Jakarta Sans", "Segoe UI", sans-serif';
      const cw = ctx.measureText(locStr).width + 36;
      const ch = 38;
      const cx = padX + 22;
      const cy = heroY + heroH - 20 - ch;
      ctx.shadowColor = 'rgba(0,0,0,0.16)';
      ctx.shadowBlur = 12;
      ctx.shadowOffsetY = 4;
      ctx.fillStyle = 'rgba(250,247,242,0.94)';
      roundRectPath(ctx, cx, cy, cw, ch, 999);
      ctx.fill();
      ctx.shadowColor = 'transparent';
      ctx.fillStyle = shadeHex(brandHex, -10);
      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      ctx.fillText(locStr, cx + cw / 2, cy + ch / 2 + 1);
      ctx.restore();
    }

    // Bottom Mosaic Grid (426px)
    const gridY = heroY + heroH + 16;
    const gridH = 426;
    const gap = 16;
    const leftW = Math.round((innerW - gap) * 0.575);
    const rightW = innerW - gap - leftW;
    const rightH = (gridH - gap) / 2;

    if (rkImgs[1]) {
      drawCoverImage(ctx, rkImgs[1], padX, gridY, leftW, gridH, rk.focusY[1], 100, 16);
    } else {
      drawPlaceholderSlot(ctx, padX, gridY, leftW, gridH, 'Foto 1', 16, false);
    }
    if (rkImgs[2]) {
      drawCoverImage(ctx, rkImgs[2], padX + leftW + gap, gridY, rightW, rightH, rk.focusY[2], 100, 16);
    } else {
      drawPlaceholderSlot(ctx, padX + leftW + gap, gridY, rightW, rightH, 'Foto 2', 16, false);
    }
    if (rkImgs[3]) {
      drawCoverImage(ctx, rkImgs[3], padX + leftW + gap, gridY + rightH + gap, rightW, rightH, rk.focusY[3], 100, 16);
    } else {
      drawPlaceholderSlot(ctx, padX + leftW + gap, gridY + rightH + gap, rightW, rightH, 'Foto 3', 16, false);
    }

    // Footer Strip (82px rounded)
    const footY = H - 38 - 82;
    const footH = 82;
    ctx.save();
    ctx.shadowColor = `rgba(${rgb.r},${rgb.g},${rgb.b},0.22)`;
    ctx.shadowBlur = 24;
    ctx.shadowOffsetY = 10;
    ctx.fillStyle = brandHex;
    roundRectPath(ctx, padX, footY, innerW, footH, 16);
    ctx.fill();
    ctx.shadowColor = 'transparent';

    ctx.textBaseline = 'middle';
    ctx.textAlign = 'left';
    ctx.fillStyle = '#fef3c7';
    ctx.font = '800 21px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillText(String(rk.footerCta || ''), padX + 32, footY + footH / 2 + 1);

    ctx.textAlign = 'right';
    ctx.fillStyle = '#ffffff';
    ctx.font = '600 16px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillText(String(rk.footerSocial || ''), W - padX - 32, footY + footH / 2 + 1);
    ctx.restore();
  }

  // =========================================================================
  // RENDERER 3: POSTER JADWAL OPEN TRIP & DAFTAR HARGA (1080 x 1350)
  // =========================================================================
  function renderSchedulePoster() {
    const W = 1080, H = 1350;
    canvas.width = W;
    canvas.height = H;
    const sc = state.sc;
    const brandHex = sc.brandColor || '#9E3F3B';
    const rgb = hexToRgb(brandHex);

    // Cream surface base
    ctx.fillStyle = '#FAF7F2';
    ctx.fillRect(0, 0, W, H);

    // 1. Hero Top (0..520)
    const heroH = 520;
    if (scBgImg) {
      drawCoverImage(ctx, scBgImg, 0, 0, W, heroH, sc.focusY);
    } else {
      const grad = ctx.createLinearGradient(0, 0, W, heroH);
      grad.addColorStop(0, '#072a3d');
      grad.addColorStop(0.55, '#0b5375');
      grad.addColorStop(1, '#0f766e');
      ctx.fillStyle = grad;
      ctx.fillRect(0, 0, W, heroH);
    }
    const scrim = ctx.createLinearGradient(0, 0, 0, heroH);
    scrim.addColorStop(0, 'rgba(6,24,34,0.85)');
    scrim.addColorStop(0.6, 'rgba(6,24,34,0.58)');
    scrim.addColorStop(1, 'rgba(6,24,34,0.82)');
    ctx.fillStyle = scrim;
    ctx.fillRect(0, 0, W, heroH);

    // Top bar: Logo + Handle | Yellow Badge
    const padX = 52;
    ctx.save();
    if (logoWhiteCanvas) {
      drawLogoContain(ctx, logoWhiteCanvas, padX, 40, 28, 28);
    }
    const wmHandle = (cfg.brand_handle || 'mauratransmandiri').toLowerCase();
    ctx.font = '700 18px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillStyle = 'rgba(255,255,255,0.92)';
    ctx.textBaseline = 'middle';
    ctx.textAlign = 'left';
    let lx = padX + (logoWhiteCanvas ? 38 : 0);
    for (const ch of [...wmHandle]) {
      ctx.fillText(ch, lx, 54);
      lx += ctx.measureText(ch).width + 3;
    }

    const badgeTxt = String(sc.badge || 'JADWAL OPEN TRIP').trim().toUpperCase();
    if (badgeTxt) {
      ctx.font = '900 18px "Plus Jakarta Sans", "Segoe UI", sans-serif';
      const bw = measureSpacedText(ctx, badgeTxt, 1.8) + 42;
      const bh = 42;
      const bx = W - padX - bw;
      ctx.fillStyle = '#fde68a';
      roundRectPath(ctx, bx, 33, bw, bh, 999);
      ctx.fill();
      ctx.fillStyle = '#681e1b';
      drawSpacedText(ctx, badgeTxt, bx + bw / 2, 54, 1.8);
    }

    // Center Hero Headlines
    let cy = 104;
    const scScript = String(sc.scriptTop || '').trim();
    if (scScript) {
      ctx.font = '60px "Great Vibes", "Cormorant Garamond", cursive';
      ctx.fillStyle = '#fde68a';
      ctx.textAlign = 'center';
      ctx.textBaseline = 'top';
      ctx.shadowColor = 'rgba(0,0,0,0.45)';
      ctx.shadowBlur = 16;
      ctx.fillText(scScript, W / 2, cy);
      cy += 64;
    }
    const scTitle = String(sc.title || 'PULAU PARI').trim().toUpperCase();
    ctx.font = '800 84px "Playfair Display", Georgia, serif';
    ctx.fillStyle = '#ffffff';
    ctx.textAlign = 'center';
    ctx.textBaseline = 'top';
    ctx.shadowColor = 'rgba(0,0,0,0.5)';
    ctx.shadowBlur = 22;
    ctx.fillText(scTitle, W / 2, cy, W - 110);
    cy += 92;

    const scDur = String(sc.duration || '').trim().toUpperCase();
    if (scDur) {
      ctx.font = '700 22px "Plus Jakarta Sans", "Segoe UI", sans-serif';
      ctx.fillStyle = '#e2e8f0';
      ctx.shadowBlur = 10;
      ctx.textBaseline = 'middle';
      drawSpacedText(ctx, scDur, W / 2, cy + 12, 3);
      cy += 38;
    }
    const scPrice = String(sc.priceLine || '').trim();
    if (scPrice) {
      ctx.font = '700 46px "Cormorant Garamond", Georgia, serif';
      ctx.fillStyle = '#fde68a';
      ctx.textAlign = 'center';
      ctx.textBaseline = 'top';
      ctx.fillText(scPrice, W / 2, cy);
    }
    ctx.restore();

    // 2. White Overlapping Schedule Card (y=440..1210, h=770)
    const cardX = 48;
    const cardY = 440;
    const cardW = W - cardX * 2;
    const cardH = 770;
    ctx.save();
    ctx.shadowColor = 'rgba(15,23,42,0.14)';
    ctx.shadowBlur = 32;
    ctx.shadowOffsetY = 12;
    ctx.fillStyle = '#ffffff';
    roundRectPath(ctx, cardX, cardY, cardW, cardH, 24);
    ctx.fill();
    ctx.shadowColor = 'transparent';
    ctx.strokeStyle = `rgba(${rgb.r},${rgb.g},${rgb.b},0.16)`;
    ctx.lineWidth = 1.5;
    ctx.stroke();

    // Card section header
    ctx.fillStyle = shadeHex(brandHex, -6);
    ctx.font = '800 18px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.textAlign = 'left';
    ctx.textBaseline = 'middle';
    ctx.fillText('KEBERANGKATAN & DAFTAR HARGA', cardX + 36, cardY + 38);
    ctx.fillStyle = `rgba(${rgb.r},${rgb.g},${rgb.b},0.14)`;
    ctx.fillRect(cardX + 36, cardY + 64, cardW - 72, 2);

    // Parse up to 6 rows (`Label | Price | Keterangan`)
    const rawRows = String(sc.rowsText || '').split(/\r?\n/).map((r) => r.trim()).filter(Boolean).slice(0, 6);
    const listTop = cardY + 80;
    const listAvailH = 540;
    const rowCount = Math.max(1, rawRows.length);
    const rowH = Math.min(92, Math.floor(listAvailH / rowCount));

    if (!rawRows.length) {
      ctx.fillStyle = '#94a3b8';
      ctx.font = '600 22px "Plus Jakarta Sans", "Segoe UI", sans-serif';
      ctx.textAlign = 'center';
      ctx.fillText('Klik "Tarik Jadwal / Harga" atau ketik daftar jadwal di panel kiri', W / 2, listTop + 160);
    } else {
      rawRows.forEach((line, idx) => {
        const parts = line.split('|').map((s) => s.trim());
        const colLeft = parts[0] || '';
        const colMid = parts[1] || '';
        const colRight = parts[2] || '';
        const ry = listTop + idx * rowH;

        if (idx % 2 === 0) {
          ctx.fillStyle = 'rgba(248,250,252,0.9)';
          roundRectPath(ctx, cardX + 28, ry + 4, cardW - 56, rowH - 10, 14);
          ctx.fill();
        }

        // Left date / tier badge
        ctx.fillStyle = `rgba(${rgb.r},${rgb.g},${rgb.b},0.10)`;
        const pillW = Math.min(340, Math.max(210, ctx.measureText(colLeft).width + 48));
        roundRectPath(ctx, cardX + 42, ry + (rowH - 48) / 2 - 1, pillW, 48, 12);
        ctx.fill();

        ctx.fillStyle = shadeHex(brandHex, -10);
        ctx.font = '800 23px "Plus Jakarta Sans", "Segoe UI", sans-serif';
        ctx.textAlign = 'left';
        ctx.textBaseline = 'middle';
        ctx.fillText(colLeft, cardX + 60, ry + rowH / 2 - 1, pillW - 36);

        // Right availability status pill (if present)
        let rightBound = cardX + cardW - 44;
        if (colRight) {
          const isFull = /penuh|full|habis/i.test(colRight);
          ctx.font = '700 18px "Plus Jakarta Sans", "Segoe UI", sans-serif';
          const stW = ctx.measureText(colRight).width + 32;
          const stX = rightBound - stW;
          const stY = ry + (rowH - 38) / 2 - 1;
          ctx.fillStyle = isFull ? '#fee2e2' : '#dcfce7';
          roundRectPath(ctx, stX, stY, stW, 38, 999);
          ctx.fill();
          ctx.fillStyle = isFull ? '#b91c1c' : '#15803d';
          ctx.textAlign = 'center';
          ctx.fillText(colRight, stX + stW / 2, ry + rowH / 2 - 1);
          rightBound = stX - 20;
        }

        // Middle/Right bold price
        if (colMid) {
          ctx.fillStyle = '#0f172a';
          ctx.font = '800 28px "Plus Jakarta Sans", "Segoe UI", sans-serif';
          ctx.textAlign = 'right';
          ctx.fillText(colMid, rightBound, ry + rowH / 2 - 1, 240);
        }
      });
    }

    // Bottom Card Box: Meeting Point + Facilities
    const metaBoxY = cardY + cardH - 126;
    ctx.fillStyle = '#FAF7F2';
    roundRectPath(ctx, cardX + 28, metaBoxY, cardW - 56, 102, 16);
    ctx.fill();
    ctx.strokeStyle = `rgba(${rgb.r},${rgb.g},${rgb.b},0.16)`;
    ctx.lineWidth = 1;
    ctx.stroke();

    ctx.textAlign = 'left';
    ctx.textBaseline = 'middle';
    ctx.fillStyle = brandHex;
    ctx.font = '800 18px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillText('MEETING POINT:  ' + String(sc.meetingPoint || '-'), cardX + 50, metaBoxY + 34, cardW - 100);
    ctx.fillStyle = '#475569';
    ctx.font = '600 18px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillText('INCLUDE:  ' + String(sc.facilities || '-'), cardX + 50, metaBoxY + 70, cardW - 100);
    ctx.restore();

    // 3. Bottom Footer Bar (1240..1350)
    const footY = 1240;
    const footH = 110;
    const fGrad = ctx.createLinearGradient(0, footY, W, footY);
    fGrad.addColorStop(0, shadeHex(brandHex, -6));
    fGrad.addColorStop(0.55, brandHex);
    fGrad.addColorStop(1, shadeHex(brandHex, 6));
    ctx.fillStyle = fGrad;
    ctx.fillRect(0, footY, W, footH);

    ctx.save();
    let fx = 44;
    if (logoWhiteCanvas) {
      drawLogoContain(ctx, logoWhiteCanvas, fx, footY + (footH - 48) / 2, 48, 48);
      fx += 66;
    }
    ctx.textAlign = 'left';
    ctx.textBaseline = 'top';
    ctx.fillStyle = '#ffffff';
    ctx.font = '800 22px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillText(String(cfg.brand_name || 'MAURA TRANS MANDIRI'), fx, footY + 28);
    ctx.fillStyle = '#fde68a';
    ctx.font = '700 18px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillText(String(sc.footerCta || ''), fx, footY + 58);

    ctx.textAlign = 'right';
    ctx.fillStyle = '#ffffff';
    ctx.font = '700 18px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillText(String(sc.footerSocial || ''), W - 44, footY + 46);
    ctx.restore();
  }

  function buildAutoCaption() {
    const wa = cfg.brand_wa || '0822-2322-6007';
    const web = cfg.brand_website || 'mauratransmandiri.com';
    const handle = '@' + (cfg.brand_handle || 'mauratransmandiri');
    const brand = cfg.brand_name || 'Maura Trans Mandiri';

    if (state.mode === 'twibbon') {
      const tw = state.tw;
      const head = String(tw.headline || '').replace(/\s+/g, ' ').trim();
      const lines = [
        `✨ ${tw.scriptTop || 'Trip Spesial'} — ${head}`,
        tw.metaText ? `📅 ${tw.metaText}` : '',
        tw.priceText ? `💰 ${tw.priceText} ${tw.priceUnit || ''}`.trim() : '',
        tw.subCaption ? `📍 ${tw.subCaption}` : '',
        '',
        `Booking & tanya jadwal langsung WhatsApp: ${wa}`,
        `🌐 ${web} | ${handle}`,
        '',
        '#pulaupari #kepulauanseribu #opentrippulaupari #privatetrip #travelindonesia #liburanseru',
      ];
      return lines.filter((l, i, arr) => l !== '' || (arr[i - 1] !== '' && i < arr.length - 1)).join('\n');
    }

    if (state.mode === 'rekap') {
      const rk = state.rk;
      return [
        `🎉 Terima kasih ${rk.bigNum} ${rk.unitWord} yang sudah mempercayakan perjalanan bersama ${brand}!`,
        `📸 ${rk.tripSub} (${rk.weekBadge}) — ${rk.locationTag}`,
        '',
        `${rk.footerCta || 'Ada kamu di sini? Yuk absen di komentar!'}`,
        `Info trip & sewa armada berikutnya 👉 WA ${wa} | 🌐 ${web}`,
        '',
        `#rekapmingguan #pulaupari #wisatapulau #opentrip #privatetrip #${cfg.brand_handle || 'travel'}`,
      ].join('\n');
    }

    const sc = state.sc;
    const rows = String(sc.rowsText || '').split(/\r?\n/).filter(Boolean).slice(0, 6).map((r) => '• ' + r);
    return [
      `📅 ${sc.badge || 'JADWAL OPEN TRIP'} — ${sc.title} (${sc.duration})`,
      `💰 ${sc.priceLine}`,
      ...rows,
      `📍 Meeting Point: ${sc.meetingPoint}`,
      `✅ Include: ${sc.facilities}`,
      '',
      `Amankan seat sekarang 👉 WA ${wa} | 🌐 ${web}`,
      '',
      `#jadwalopentrip #pulaupari #kepulauanseribu #pakettrip #${cfg.brand_handle || 'travel'}`,
    ].join('\n');
  }

  function updateAutoCaption(force = false) {
    const box = document.getElementById('csCaptionBox');
    if (!box || (captionDirty && !force)) return;
    box.value = buildAutoCaption();
  }

  function render() {
    saveState();
    const resBadge = document.getElementById('csResolutionBadge');
    const toggle = (id, show) => document.getElementById(id)?.classList.toggle('d-none', !show);

    if (state.mode === 'twibbon') {
      renderTwibbon({ transparentOnly: false, previewBgFill: false });
      if (resBadge) resBadge.textContent = '1080 × 1920 px (9:16 Reels / TikTok)';
    } else if (state.mode === 'rekap') {
      if (state.rk.layout === 'opsi_b') renderRekapOpsiB();
      else renderRekapOpsiA();
      if (resBadge) resBadge.textContent = '1080 × 1350 px (4:5 Feed IG)';
    } else {
      renderSchedulePoster();
      if (resBadge) resBadge.textContent = '1080 × 1350 px (4:5 Poster Jadwal)';
    }

    toggle('csTwibbonControls', state.mode === 'twibbon');
    toggle('csRekapControls', state.mode === 'rekap');
    toggle('csScheduleControls', state.mode === 'schedule');
    toggle('csExportTwibbonWrap', state.mode === 'twibbon');
    toggle('csExportRekapWrap', state.mode === 'rekap');
    toggle('csExportScheduleWrap', state.mode === 'schedule');

    // Toggle Foto 4 slot visibility when switching Opsi A (4 grid) vs Opsi B (3 grid)
    const slot4 = document.getElementById('csSlotCard4');
    if (slot4) {
      slot4.classList.toggle('opacity-50', state.mode === 'rekap' && state.rk.layout === 'opsi_b');
    }
    updateAutoCaption(false);
  }

  // =========================================================================
  // UI BINDING
  // =========================================================================
  function bindVal(id, obj, key, eventName = 'input') {
    const el = document.getElementById(id);
    if (!el) return;
    el.value = obj[key] ?? '';
    el.addEventListener(eventName, () => {
      obj[key] = el.type === 'range' || el.type === 'number' ? Number(el.value) : el.value;
      render();
    });
  }

  function syncFormInputs() {
    const map = [
      ['twScrimTheme', state.tw, 'scrimTheme'],
      ['twPosition', state.tw, 'position'],
      ['twLogoMode', state.tw, 'logoMode'],
      ['twWatermark', state.tw, 'watermark'],
      ['twScriptTop', state.tw, 'scriptTop'],
      ['twHeadline', state.tw, 'headline'],
      ['twSubMode', state.tw, 'subMode'],
      ['twMetaText', state.tw, 'metaText'],
      ['twPriceText', state.tw, 'priceText'],
      ['twPriceUnit', state.tw, 'priceUnit'],
      ['twSubCaption', state.tw, 'subCaption'],
      ['twBotTag', state.tw, 'botTag'],
      ['twPillColor', state.tw, 'pillColor'],
      ['twFocusY', state.tw, 'focusY'],
      ['twZoom', state.tw, 'zoom'],
      ['rkBigNum', state.rk, 'bigNum'],
      ['rkUnitWord', state.rk, 'unitWord'],
      ['rkWeekBadge', state.rk, 'weekBadge'],
      ['rkEyebrow', state.rk, 'eyebrow'],
      ['rkTripSub', state.rk, 'tripSub'],
      ['rkLocationTag', state.rk, 'locationTag'],
      ['rkFooterName', state.rk, 'footerName'],
      ['rkFooterSub', state.rk, 'footerSub'],
      ['rkFooterCta', state.rk, 'footerCta'],
      ['rkFooterSocial', state.rk, 'footerSocial'],
      ['rkBrandColor', state.rk, 'brandColor'],
      ['scBadge', state.sc, 'badge'],
      ['scScriptTop', state.sc, 'scriptTop'],
      ['scDuration', state.sc, 'duration'],
      ['scTitle', state.sc, 'title'],
      ['scPriceLine', state.sc, 'priceLine'],
      ['scRows', state.sc, 'rowsText'],
      ['scMeetingPoint', state.sc, 'meetingPoint'],
      ['scFacilities', state.sc, 'facilities'],
      ['scFooterCta', state.sc, 'footerCta'],
      ['scFooterSocial', state.sc, 'footerSocial'],
      ['scBrandColor', state.sc, 'brandColor'],
      ['scFocusY', state.sc, 'focusY'],
    ];
    map.forEach(([id, obj, key]) => {
      const el = document.getElementById(id);
      if (el) el.value = obj[key] ?? '';
    });
    const botChk = document.getElementById('twHasBotScrim');
    if (botChk) botChk.checked = Boolean(state.tw.hasBotScrim);

    for (let i = 0; i < 5; i++) {
      const fEl = document.getElementById(`rkFocus${i}`);
      if (fEl) fEl.value = state.rk.focusY[i] ?? 50;
    }

    document.querySelectorAll('[data-cs-mode]').forEach((b) => {
      b.classList.toggle('active', b.getAttribute('data-cs-mode') === state.mode);
    });
    document.querySelectorAll('[data-tw-preset]').forEach((b) => {
      b.classList.toggle('active', b.getAttribute('data-tw-preset') === state.twPreset);
    });
    document.querySelectorAll('[data-rk-layout]').forEach((b) => {
      b.classList.toggle('active', b.getAttribute('data-rk-layout') === state.rk.layout);
    });

    const priceFields = document.getElementById('twPriceFields');
    if (priceFields) {
      priceFields.classList.toggle('d-none', state.tw.subMode === 'pill');
    }
    const twMetaLbl = document.getElementById('twMetaLabel');
    if (twMetaLbl) {
      twMetaLbl.textContent = state.tw.subMode === 'pill' ? 'Teks Pill Badge' : 'Meta / Durasi (di tengah garis)';
    }
    const rkNameWrap = document.getElementById('rkOpsiAOnlyFields');
    const rkEyeWrap = document.getElementById('rkOpsiBOnlyFields');
    if (rkNameWrap) rkNameWrap.classList.toggle('d-none', state.rk.layout === 'opsi_b');
    if (rkEyeWrap) rkEyeWrap.classList.toggle('d-none', state.rk.layout !== 'opsi_b');
  }

  function wireControls() {
    // Mode switch
    document.querySelectorAll('[data-cs-mode]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const m = btn.getAttribute('data-cs-mode');
        state.mode = ['twibbon', 'rekap', 'schedule'].includes(m) ? m : 'twibbon';
        captionDirty = false;
        syncFormInputs();
        render();
        loadDbPresets();
        if (state.mode === 'schedule' && !toursCache.length) {
          loadTours(false);
        }
      });
    });

    // Company selector (Super Admin)
    const compSel = document.getElementById('csCompanySelect');
    if (compSel) {
      compSel.addEventListener('change', () => {
        const u = new URL(location.href);
        u.searchParams.set('company_id', compSel.value);
        location.href = u.toString();
      });
    }

    // Twibbon presets
    document.querySelectorAll('[data-tw-preset]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const key = btn.getAttribute('data-tw-preset');
        const p = TWIBBON_PRESETS[key];
        if (!p) return;
        state.twPreset = key;
        Object.assign(state.tw, p);
        syncFormInputs();
        render();
      });
    });

    // Rekap layout switch
    document.querySelectorAll('[data-rk-layout]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.rk.layout = btn.getAttribute('data-rk-layout') === 'opsi_b' ? 'opsi_b' : 'opsi_a';
        syncFormInputs();
        render();
      });
    });

    // Inputs
    bindVal('twScrimTheme', state.tw, 'scrimTheme', 'change');
    bindVal('twPosition', state.tw, 'position', 'change');
    bindVal('twLogoMode', state.tw, 'logoMode', 'change');
    bindVal('twWatermark', state.tw, 'watermark');
    bindVal('twScriptTop', state.tw, 'scriptTop');
    bindVal('twHeadline', state.tw, 'headline');
    bindVal('twMetaText', state.tw, 'metaText');
    bindVal('twPriceText', state.tw, 'priceText');
    bindVal('twPriceUnit', state.tw, 'priceUnit');
    bindVal('twSubCaption', state.tw, 'subCaption');
    bindVal('twBotTag', state.tw, 'botTag');
    bindVal('twPillColor', state.tw, 'pillColor');
    bindVal('twFocusY', state.tw, 'focusY');
    bindVal('twZoom', state.tw, 'zoom');

    const subModeSel = document.getElementById('twSubMode');
    if (subModeSel) {
      subModeSel.addEventListener('change', () => {
        state.tw.subMode = subModeSel.value === 'pill' ? 'pill' : 'price';
        syncFormInputs();
        render();
      });
    }

    const botChk = document.getElementById('twHasBotScrim');
    if (botChk) {
      botChk.addEventListener('change', () => {
        state.tw.hasBotScrim = botChk.checked;
        render();
      });
    }

    bindVal('rkBigNum', state.rk, 'bigNum');
    bindVal('rkUnitWord', state.rk, 'unitWord');
    bindVal('rkWeekBadge', state.rk, 'weekBadge');
    bindVal('rkEyebrow', state.rk, 'eyebrow');
    bindVal('rkTripSub', state.rk, 'tripSub');
    bindVal('rkLocationTag', state.rk, 'locationTag');
    bindVal('rkFooterName', state.rk, 'footerName');
    bindVal('rkFooterSub', state.rk, 'footerSub');
    bindVal('rkFooterCta', state.rk, 'footerCta');
    bindVal('rkFooterSocial', state.rk, 'footerSocial');
    bindVal('rkBrandColor', state.rk, 'brandColor');

    bindVal('scBadge', state.sc, 'badge');
    bindVal('scScriptTop', state.sc, 'scriptTop');
    bindVal('scDuration', state.sc, 'duration');
    bindVal('scTitle', state.sc, 'title');
    bindVal('scPriceLine', state.sc, 'priceLine');
    bindVal('scRows', state.sc, 'rowsText');
    bindVal('scMeetingPoint', state.sc, 'meetingPoint');
    bindVal('scFacilities', state.sc, 'facilities');
    bindVal('scFooterCta', state.sc, 'footerCta');
    bindVal('scFooterSocial', state.sc, 'footerSocial');
    bindVal('scBrandColor', state.sc, 'brandColor');
    bindVal('scFocusY', state.sc, 'focusY');

    // Swatches for brand color
    document.querySelectorAll('[data-brand-swatch]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const col = btn.getAttribute('data-brand-swatch');
        state.rk.brandColor = col;
        state.sc.brandColor = col;
        state.tw.pillColor = col;
        syncFormInputs();
        render();
      });
    });

    // Twibbon Background Photo upload
    const twFile = document.getElementById('twBgFile');
    if (twFile) {
      twFile.addEventListener('change', async () => {
        const file = twFile.files && twFile.files[0];
        if (!file) return;
        try {
          const { img } = await readImageFile(file);
          twBgImg = img;
          document.getElementById('twBgClearBtn')?.classList.remove('d-none');
          document.getElementById('btnDlTwibbonJpg')?.classList.remove('disabled');
          render();
        } catch (err) {
          alert(err.message || 'Gagal membaca gambar.');
        }
      });
    }
    document.getElementById('twBgClearBtn')?.addEventListener('click', () => {
      twBgImg = null;
      if (twFile) twFile.value = '';
      document.getElementById('twBgClearBtn')?.classList.add('d-none');
      render();
    });

    // Rekap single & bulk photo uploads
    for (let i = 0; i < 5; i++) {
      const inp = document.getElementById(`rkFile${i}`);
      const clearBtn = document.getElementById(`rkClear${i}`);
      const focusInp = document.getElementById(`rkFocus${i}`);
      const thumb = document.getElementById(`rkThumb${i}`);

      if (inp) {
        inp.addEventListener('change', async () => {
          const file = inp.files && inp.files[0];
          if (!file) return;
          try {
            const { img, dataUrl } = await readImageFile(file);
            rkImgs[i] = img;
            if (thumb) thumb.innerHTML = `<img src="${dataUrl}" alt="">`;
            clearBtn?.classList.remove('d-none');
            render();
          } catch (err) {
            alert(err.message || 'Gagal membaca foto.');
          }
        });
      }
      if (clearBtn) {
        clearBtn.addEventListener('click', () => {
          rkImgs[i] = null;
          if (inp) inp.value = '';
          if (thumb) thumb.innerHTML = '<i class="bi bi-image"></i>';
          clearBtn.classList.add('d-none');
          render();
        });
      }
      if (focusInp) {
        focusInp.addEventListener('input', () => {
          state.rk.focusY[i] = Number(focusInp.value);
          render();
        });
      }
    }

    const bulkInp = document.getElementById('rkBulkFiles');
    if (bulkInp) {
      bulkInp.addEventListener('change', async () => {
        const files = [...(bulkInp.files || [])].slice(0, 5);
        if (!files.length) return;
        let idx = 0;
        for (const f of files) {
          while (idx < 5 && rkImgs[idx] !== null) idx++;
          if (idx >= 5) break;
          try {
            const { img, dataUrl } = await readImageFile(f);
            rkImgs[idx] = img;
            const thumb = document.getElementById(`rkThumb${idx}`);
            if (thumb) thumb.innerHTML = `<img src="${dataUrl}" alt="">`;
            document.getElementById(`rkClear${idx}`)?.classList.remove('d-none');
            idx++;
          } catch (e) {}
        }
        bulkInp.value = '';
        render();
      });
    }

    // Fetch real booking stats button
    const fetchBtn = document.getElementById('btnFetchStats');
    if (fetchBtn) {
      const setPeriodPreset = (preset) => {
        const fromInp = document.getElementById('csStatsFrom');
        const toInp = document.getElementById('csStatsTo');
        if (!fromInp || !toInp) return;
        const now = new Date();
        const fmt = (d) => d.toISOString().slice(0, 10);
        if (preset === 'last_week') {
          const day = (now.getDay() + 6) % 7; // Mon=0
          const thisMon = new Date(now.getFullYear(), now.getMonth(), now.getDate() - day);
          const lastMon = new Date(thisMon.getFullYear(), thisMon.getMonth(), thisMon.getDate() - 7);
          const lastSun = new Date(lastMon.getFullYear(), lastMon.getMonth(), lastMon.getDate() + 6);
          fromInp.value = fmt(lastMon);
          toInp.value = fmt(lastSun);
          state.rk.weekBadge = 'MINGGU LALU';
          state.rk.eyebrow = 'REKAP TRIP MINGGU LALU';
        } else if (preset === 'this_month') {
          const first = new Date(now.getFullYear(), now.getMonth(), 1);
          fromInp.value = fmt(first);
          toInp.value = fmt(now);
          state.rk.weekBadge = 'BULAN INI';
          state.rk.eyebrow = 'REKAP TRIP BULAN INI';
        } else if (preset === 'last_30') {
          const prev = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 29);
          fromInp.value = fmt(prev);
          toInp.value = fmt(now);
          state.rk.weekBadge = '30 HARI TERAKHIR';
          state.rk.eyebrow = 'REKAP 30 HARI TERAKHIR';
        }
        syncFormInputs();
        render();
      };

      document.querySelectorAll('[data-stats-preset]').forEach((b) => {
        b.addEventListener('click', () => {
          setPeriodPreset(b.getAttribute('data-stats-preset'));
          fetchBtn.click();
        });
      });

      fetchBtn.addEventListener('click', async () => {
        const fromVal = document.getElementById('csStatsFrom')?.value || '';
        const toVal = document.getElementById('csStatsTo')?.value || '';
        const srcVal = document.getElementById('csStatsSource')?.value || 'all';
        const infoEl = document.getElementById('csStatsResult');
        const origHtml = fetchBtn.innerHTML;
        fetchBtn.disabled = true;
        fetchBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Menghitung...';
        try {
          const u = new URL(cfg.stats_url, location.origin);
          u.searchParams.set('company_id', cid);
          if (fromVal) u.searchParams.set('from', fromVal);
          if (toVal) u.searchParams.set('to', toVal);
          u.searchParams.set('source', srcVal);
          const res = await fetch(u.toString(), { headers: { Accept: 'application/json' } });
          if (!res.ok) throw new Error('HTTP ' + res.status);
          const j = await res.json();
          if (!j.ok) throw new Error('Gagal membaca statistik');
          state.rk.bigNum = j.suggested_plus || String(j.total_count || 0);
          syncFormInputs();
          render();
          if (infoEl) {
            infoEl.classList.remove('d-none');
            infoEl.innerHTML =
              `Total: <strong>${j.total_count}</strong> ` +
              `(Wisata: ${j.tour_pax} pax / ${j.tour_cnt} ord, ` +
              `Travel: ${j.travel_pax} pnp / ${j.travel_cnt} ord, ` +
              `Rental: ${j.rental_cnt} ord) — diisi <strong>${j.suggested_plus}</strong>`;
          }
        } catch (err) {
          if (infoEl) {
            infoEl.classList.remove('d-none');
            infoEl.textContent = 'Gagal menarik data booking: ' + (err.message || 'error');
          }
        } finally {
          fetchBtn.disabled = false;
          fetchBtn.innerHTML = origHtml;
        }
      });
    }

    // Export handlers
    const triggerDownload = (dataUrl, filename) => {
      const a = document.createElement('a');
      a.href = dataUrl;
      a.download = filename;
      document.body.appendChild(a);
      a.click();
      a.remove();
    };

    const slug = (s) => String(s || 'konten').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '').slice(0, 40) || 'konten';
    const compSlug = slug(cfg.company_code || 'vst');

    document.getElementById('btnDlTwibbonPng')?.addEventListener('click', async () => {
      if (document.fonts && document.fonts.ready) await document.fonts.ready;
      renderTwibbon({ transparentOnly: true });
      const url = canvas.toDataURL('image/png');
      render();
      triggerDownload(url, `twibbon-${compSlug}-${slug(state.tw.headline)}-TRANSPARAN.png`);
    });

    document.getElementById('btnDlTwibbonJpg')?.addEventListener('click', async () => {
      if (document.fonts && document.fonts.ready) await document.fonts.ready;
      renderTwibbon({ transparentOnly: false, previewBgFill: true });
      const url = canvas.toDataURL('image/jpeg', 0.94);
      render();
      triggerDownload(url, `twibbon-${compSlug}-${slug(state.tw.headline)}.jpg`);
    });

    document.getElementById('btnDlRekapJpg')?.addEventListener('click', async () => {
      if (document.fonts && document.fonts.ready) await document.fonts.ready;
      render();
      const url = canvas.toDataURL('image/jpeg', 0.94);
      triggerDownload(url, `rekap-${compSlug}-${state.rk.layout}-${new Date().toISOString().slice(0, 10)}.jpg`);
    });

    document.getElementById('btnDlRekapPng')?.addEventListener('click', async () => {
      if (document.fonts && document.fonts.ready) await document.fonts.ready;
      render();
      const url = canvas.toDataURL('image/png');
      triggerDownload(url, `rekap-${compSlug}-${state.rk.layout}-${new Date().toISOString().slice(0, 10)}.png`);
    });

    document.getElementById('btnDlScheduleJpg')?.addEventListener('click', async () => {
      if (document.fonts && document.fonts.ready) await document.fonts.ready;
      render();
      const url = canvas.toDataURL('image/jpeg', 0.94);
      triggerDownload(url, `jadwal-${compSlug}-${slug(state.sc.title)}-${new Date().toISOString().slice(0, 10)}.jpg`);
    });

    document.getElementById('btnDlSchedulePng')?.addEventListener('click', async () => {
      if (document.fonts && document.fonts.ready) await document.fonts.ready;
      render();
      const url = canvas.toDataURL('image/png');
      triggerDownload(url, `jadwal-${compSlug}-${slug(state.sc.title)}-${new Date().toISOString().slice(0, 10)}.png`);
    });

    // Schedule mode photo upload
    const scFile = document.getElementById('scBgFile');
    if (scFile) {
      scFile.addEventListener('change', async () => {
        const file = scFile.files && scFile.files[0];
        if (!file) return;
        try {
          const { img } = await readImageFile(file);
          scBgImg = img;
          document.getElementById('scBgClearBtn')?.classList.remove('d-none');
          render();
        } catch (err) {
          alert(err.message || 'Gagal membaca gambar.');
        }
      });
    }
    document.getElementById('scBgClearBtn')?.addEventListener('click', () => {
      scBgImg = null;
      if (scFile) scFile.value = '';
      document.getElementById('scBgClearBtn')?.classList.add('d-none');
      render();
    });

    // Fetch tour catalog & schedules
    document.getElementById('btnFetchTours')?.addEventListener('click', () => loadTours(true));
    document.getElementById('scPkgSelect')?.addEventListener('change', () => applyTourSelection());

    // Auto-caption controls
    const capBox = document.getElementById('csCaptionBox');
    if (capBox) {
      capBox.addEventListener('input', () => { captionDirty = true; });
    }
    document.getElementById('btnRefreshCaption')?.addEventListener('click', () => {
      captionDirty = false;
      updateAutoCaption(true);
    });
    const copyBtn = document.getElementById('btnCopyCaption');
    if (copyBtn && capBox) {
      copyBtn.addEventListener('click', async () => {
        try {
          if (navigator.clipboard && navigator.clipboard.writeText) {
            await navigator.clipboard.writeText(capBox.value);
          } else {
            capBox.select();
            document.execCommand('copy');
          }
          const orig = copyBtn.innerHTML;
          copyBtn.innerHTML = '<i class="bi bi-check2 me-1"></i>Tersalin!';
          setTimeout(() => { copyBtn.innerHTML = orig; }, 1600);
        } catch (e) {
          capBox.select();
          document.execCommand('copy');
        }
      });
    }

    // Database presets controls
    document.getElementById('btnLoadDbPreset')?.addEventListener('click', () => applySelectedDbPreset());
    document.getElementById('btnSaveDbPreset')?.addEventListener('click', () => saveDbPreset());
    document.getElementById('btnDelDbPreset')?.addEventListener('click', () => deleteDbPreset());

    // Reset button
    document.getElementById('btnResetStudio')?.addEventListener('click', () => {
      localStorage.removeItem(STORAGE_KEY);
      const fresh = defaultState();
      state.twPreset = fresh.twPreset;
      state.tw = fresh.tw;
      state.rk = fresh.rk;
      state.sc = fresh.sc;
      captionDirty = false;
      syncFormInputs();
      render();
    });
  }

  function showPresetMsg(text, isErr = false) {
    const el = document.getElementById('csPresetMsg');
    if (!el) return;
    el.textContent = text;
    el.className = 'cs-hint mt-1 ' + (isErr ? 'text-danger fw-semibold' : 'text-success fw-semibold');
    el.classList.remove('d-none');
    setTimeout(() => el.classList.add('d-none'), 3500);
  }

  function renderPresetOptions() {
    const sel = document.getElementById('csPresetSelect');
    if (!sel) return;
    const prev = sel.value;
    sel.innerHTML = '<option value="">-- Pilih Preset DB --</option>';
    dbPresetsCache.forEach((p) => {
      const opt = document.createElement('option');
      opt.value = String(p.id);
      opt.textContent = p.name;
      sel.appendChild(opt);
    });
    if (prev && dbPresetsCache.some((p) => String(p.id) === prev)) {
      sel.value = prev;
    }
  }

  async function loadDbPresets() {
    if (!cfg.presets_url) return;
    try {
      const u = new URL(cfg.presets_url, location.origin);
      u.searchParams.set('company_id', cid);
      u.searchParams.set('mode', state.mode);
      const res = await fetch(u.toString(), { headers: { Accept: 'application/json' } });
      if (!res.ok) return;
      const j = await res.json();
      if (j.ok && Array.isArray(j.presets)) {
        dbPresetsCache = j.presets;
        renderPresetOptions();
      }
    } catch (e) {}
  }

  function getActiveModePayload() {
    if (state.mode === 'twibbon') return state.tw;
    if (state.mode === 'rekap') return state.rk;
    return state.sc;
  }

  function applySelectedDbPreset() {
    const sel = document.getElementById('csPresetSelect');
    if (!sel || !sel.value) {
      showPresetMsg('Pilih preset dari daftar terlebih dahulu.', true);
      return;
    }
    const found = dbPresetsCache.find((p) => String(p.id) === sel.value);
    if (!found || !found.payload) return;
    Object.assign(getActiveModePayload(), found.payload);
    captionDirty = false;
    syncFormInputs();
    render();
    showPresetMsg(`Preset "${found.name}" dimuat.`);
  }

  async function saveDbPreset() {
    const nameInp = document.getElementById('csPresetName');
    const name = (nameInp?.value || '').trim();
    if (!name) {
      showPresetMsg('Isi nama preset baru sebelum menyimpan.', true);
      nameInp?.focus();
      return;
    }
    try {
      const fd = new FormData();
      fd.set('csrf_token', cfg.csrf_token || '');
      fd.set('company_id', cid);
      fd.set('mode', state.mode);
      fd.set('action', 'save');
      fd.set('name', name);
      fd.set('payload_json', JSON.stringify(getActiveModePayload()));
      const res = await fetch(cfg.presets_url, { method: 'POST', body: fd });
      const j = await res.json();
      if (!res.ok || !j.ok) throw new Error(j.error || 'Gagal menyimpan preset.');
      dbPresetsCache = j.presets || [];
      renderPresetOptions();
      const sel = document.getElementById('csPresetSelect');
      if (sel && j.id) sel.value = String(j.id);
      if (nameInp) nameInp.value = '';
      showPresetMsg(`Preset "${name}" tersimpan di database.`);
    } catch (err) {
      showPresetMsg(err.message || 'Gagal menyimpan preset.', true);
    }
  }

  async function deleteDbPreset() {
    const sel = document.getElementById('csPresetSelect');
    const delId = sel?.value || '';
    if (!delId) {
      showPresetMsg('Pilih preset yang ingin dihapus.', true);
      return;
    }
    try {
      const fd = new FormData();
      fd.set('csrf_token', cfg.csrf_token || '');
      fd.set('company_id', cid);
      fd.set('mode', state.mode);
      fd.set('action', 'delete');
      fd.set('id', delId);
      const res = await fetch(cfg.presets_url, { method: 'POST', body: fd });
      const j = await res.json();
      if (!res.ok || !j.ok) throw new Error(j.error || 'Gagal menghapus preset.');
      dbPresetsCache = j.presets || [];
      renderPresetOptions();
      showPresetMsg('Preset dihapus.');
    } catch (err) {
      showPresetMsg(err.message || 'Gagal menghapus preset.', true);
    }
  }

  function applyTourSelection() {
    const sel = document.getElementById('scPkgSelect');
    if (!sel || !sel.value) return;
    const pkg = toursCache.find((p) => String(p.id) === sel.value);
    if (!pkg) return;

    const isOpen = pkg.trip_mode === 'open_trip';
    state.sc.badge = isOpen ? 'JADWAL OPEN TRIP' : 'PAKET PRIVATE TRIP';
    state.sc.scriptTop = isOpen ? 'Open Trip Spesial' : 'Private Trip & Gathering';
    state.sc.title = String(pkg.destination || pkg.name || 'WISATA').split(',')[0].toUpperCase();
    state.sc.duration = pkg.duration_label || '2 HARI 1 MALAM';
    state.sc.priceLine = (pkg.headline_text || 'HUBUNGI ADMIN') + ' / ORANG';
    state.sc.meetingPoint = pkg.meeting_point || 'Pelabuhan Kali Adem, Muara Angke';

    let rows = [];
    if (isOpen && Array.isArray(pkg.schedules) && pkg.schedules.length) {
      rows = pkg.schedules.map((s) => `${s.date_label} | ${s.price_text} | ${s.note}`);
    } else if (Array.isArray(pkg.tiers) && pkg.tiers.length) {
      rows = pkg.tiers.map((t) => `${t.label} | ${t.price_text} | ${t.note}`);
    } else if (Array.isArray(pkg.schedules) && pkg.schedules.length) {
      rows = pkg.schedules.map((s) => `${s.date_label} | ${s.price_text} | ${s.note}`);
    }
    if (rows.length) {
      state.sc.rowsText = rows.slice(0, 6).join('\n');
    }

    const infoEl = document.getElementById('scToursInfo');
    if (infoEl) {
      infoEl.classList.remove('d-none');
      infoEl.textContent = `Terisi otomatis dari paket "${pkg.name}" (${rows.length} baris jadwal/tier harga).`;
    }
    captionDirty = false;
    syncFormInputs();
    render();
  }

  async function loadTours(applyNow = false) {
    if (!cfg.tours_url) return;
    const sel = document.getElementById('scPkgSelect');
    const infoEl = document.getElementById('scToursInfo');
    try {
      const u = new URL(cfg.tours_url, location.origin);
      u.searchParams.set('company_id', cid);
      const res = await fetch(u.toString(), { headers: { Accept: 'application/json' } });
      if (!res.ok) throw new Error('HTTP ' + res.status);
      const j = await res.json();
      toursCache = Array.isArray(j.packages) ? j.packages : [];
      if (sel) {
        sel.innerHTML = '';
        if (!toursCache.length) {
          sel.innerHTML = '<option value="">Belum ada paket wisata aktif — silakan isi manual</option>';
        } else {
          toursCache.forEach((p) => {
            const opt = document.createElement('option');
            opt.value = String(p.id);
            opt.textContent = `${p.name} (${p.schedules?.length || 0} jadwal, ${p.tiers?.length || 0} tier)`;
            sel.appendChild(opt);
          });
          if (applyNow) applyTourSelection();
        }
      }
    } catch (err) {
      if (infoEl) {
        infoEl.classList.remove('d-none');
        infoEl.textContent = 'Gagal memuat katalog paket: ' + (err.message || 'error');
      }
    }
  }

  async function init() {
    syncFormInputs();
    wireControls();
    await loadLogoDataUri();
    loadDbPresets();
    loadTours(false);
    if (document.fonts && document.fonts.ready) {
      document.fonts.ready.then(() => render()).catch(() => {});
    }
    render();
  }

  init();
})();
