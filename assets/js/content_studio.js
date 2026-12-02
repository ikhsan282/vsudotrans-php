/**
 * Studio Konten VSudoTrans v3 — Canvas 2D Engine Multi-Vertikal (Travel, PO Bus & Wisata)
 * Mendukung 10 preset Twibbon 9:16 (4 bingkai), 5 layout Rekap/Showcase (4:5 & 1:1),
 * 4 tema Poster Tarif/Jadwal/Armada (4:5, 1:1 & 9:16 Story), serta tarik data langsung dari DB.
 * Seluruh logo dirender via Data URI lokal agar export bebas CORS taint.
 */
(function () {
  'use strict';

  const cfg = window.VST_CONTENT_STUDIO || {};
  const cid = String(cfg.company_id || 1);
  const STORAGE_KEY = 'vst_content_studio_v3_' + cid;
  const DEFAULT_VERTICAL = ['bus', 'travel', 'wisata'].includes(cfg.default_vertical)
    ? cfg.default_vertical
    : 'wisata';

  const waNum = cfg.brand_wa || '0822-2322-6007';
  const brandHandle = cfg.brand_handle || 'mauratransmandiri';
  const brandWebsite = cfg.brand_website || 'mauratransmandiri.com';
  const brandNameFull = cfg.brand_name || 'MAURA TRANS MANDIRI';
  const shortBrand = brandNameFull.split(' ')[0] || 'KAMI';

  const TWIBBON_PRESETS = {
    travel_d2d: {
      cat: 'travel',
      scrimTheme: 'red',
      frameStyle: 'ribbon_badge',
      headlineFont: 'sans',
      textScale: 100,
      accentColor: '#fde68a',
      position: 'top',
      hasBotScrim: true,
      scriptTop: '24 Jam Door to Door',
      headline: 'TRAVEL\nANTAR KOTA',
      subMode: 'pill',
      metaText: 'JABODETABEK ⇄ JAWA BARAT & JATENG',
      priceText: '',
      priceUnit: '',
      subCaption: 'Bandung • Cirebon • Jogja • Solo • Semarang • Malang',
      botTag: 'JEMPUT DEPAN RUMAH • WA ' + waNum,
    },
    travel_promo: {
      cat: 'travel',
      scrimTheme: 'royal',
      frameStyle: 'ribbon_badge',
      headlineFont: 'sans',
      textScale: 100,
      accentColor: '#fde68a',
      position: 'top',
      hasBotScrim: true,
      scriptTop: 'Promo Tarif Spesial',
      headline: 'TRAVEL EKSEKUTIF\nVIA TOL',
      subMode: 'price',
      metaText: 'BERANGKAT SETIAP HARI',
      priceText: 'MULAI 230K',
      priceUnit: '/ seat',
      subCaption: 'Hiace Premio & Commuter • Full AC • Gratis Jemput',
      botTag: 'PESAN KURSI SEKARANG • WA ' + waNum,
    },
    travel_carter: {
      cat: 'travel',
      scrimTheme: 'midnight',
      frameStyle: 'bold_stripe',
      headlineFont: 'sans',
      textScale: 96,
      accentColor: '#fde68a',
      position: 'top',
      hasBotScrim: true,
      scriptTop: 'Private Charter & Drop',
      headline: 'CARTER DROP\n& KIRIM PAKET',
      subMode: 'pill',
      metaText: 'AVANZA • INNOVA • HIACE • ELF LONG',
      priceText: '',
      priceUnit: '',
      subCaption: 'Bebas Pilih Jam Berangkat • Antar Alamat • Aman & Cepat',
      botTag: 'BOOKING CARTER 24 JAM • WA ' + waNum,
    },
    bus_pariwisata: {
      cat: 'bus',
      scrimTheme: 'emerald',
      frameStyle: 'gold_frame',
      headlineFont: 'sans',
      textScale: 100,
      accentColor: '#fde68a',
      position: 'top',
      hasBotScrim: true,
      scriptTop: 'Nyaman, Aman & Terawat',
      headline: 'SEWA BUS\nPARIWISATA',
      subMode: 'pill',
      metaText: 'BIG BUS 59 SEAT • MEDIUM 31 SEAT',
      priceText: '',
      priceUnit: '',
      subCaption: 'Jetbus 3+ • Full AC • Reclining Seat • TV Karaoke • Charger',
      botTag: 'INFO & PENAWARAN SEWA • WA ' + waNum,
    },
    bus_studytour: {
      cat: 'bus',
      scrimTheme: 'royal',
      frameStyle: 'bold_stripe',
      headlineFont: 'sans',
      textScale: 98,
      accentColor: '#fde68a',
      position: 'top',
      hasBotScrim: true,
      scriptTop: 'Spesial Rombongan',
      headline: 'STUDY TOUR &\nGATHERING',
      subMode: 'pill',
      metaText: 'SEKOLAH • KANTOR • KOMUNITAS • INSTANSI',
      priceText: '',
      priceUnit: '',
      subCaption: 'Harga Terbaik Rombongan • Crew Berpengalaman • Izin Resmi',
      botTag: 'KONSULTASI JADWAL • WA ' + waNum,
    },
    bus_ziarah: {
      cat: 'bus',
      scrimTheme: 'emerald',
      frameStyle: 'gold_frame',
      headlineFont: 'serif',
      textScale: 100,
      accentColor: '#fde68a',
      position: 'top',
      hasBotScrim: true,
      scriptTop: 'Perjalanan Berkah & Nyaman',
      headline: 'BUS ZIARAH\n& WISATA RELIGI',
      subMode: 'pill',
      metaText: 'WALI SONGO • JABODETABEK • JAWA–BALI',
      priceText: '',
      priceUnit: '',
      subCaption: 'Armada Bersih Wangi • Bagasi Luas • Crew Sabar & Ramah',
      botTag: 'RESERVASI ROMBONGAN • WA ' + waNum,
    },
    bus_showcase: {
      cat: 'bus',
      scrimTheme: 'carbon',
      frameStyle: 'bold_stripe',
      headlineFont: 'sans',
      textScale: 100,
      accentColor: '#fde68a',
      position: 'top',
      hasBotScrim: true,
      scriptTop: 'Armada Siap Berangkat',
      headline: 'JETBUS 3+\nSHD LUXURY',
      subMode: 'price',
      metaText: 'KAPASITAS HINGGA 59 SEAT',
      priceText: 'READY UNIT',
      priceUnit: 'Jawa & Bali',
      subCaption: 'Air Suspension • Audio Karaoke • Dispenser • Port USB',
      botTag: 'CEK KETERSEDIAAN UNIT • WA ' + waNum,
    },
    open_trip: {
      cat: 'wisata',
      scrimTheme: 'ocean',
      frameStyle: 'clean',
      headlineFont: 'serif',
      textScale: 100,
      accentColor: '#fde68a',
      position: 'top',
      hasBotScrim: false,
      scriptTop: 'Open Trip',
      headline: 'WISATA\nNUSANTARA',
      subMode: 'price',
      metaText: '2 HARI 1 MALAM',
      priceText: 'CUMA 400K',
      priceUnit: '/ orang',
      subCaption: 'Pulau Pari • Dieng • Bromo • Jogja • Bandung',
      botTag: '',
    },
    private_trip: {
      cat: 'wisata',
      scrimTheme: 'ocean',
      frameStyle: 'gold_frame',
      headlineFont: 'serif',
      textScale: 100,
      accentColor: '#fde68a',
      position: 'top',
      hasBotScrim: false,
      scriptTop: 'Private Trip & Gathering',
      headline: 'LIBURAN\nROMBONGAN',
      subMode: 'price',
      metaText: 'BEBAS PILIH TANGGAL',
      priceText: 'MULAI 390K',
      priceUnit: '/ orang',
      subCaption: 'Dokumentasi Lengkap • Transport PP • Penginapan Nyaman',
      botTag: 'CUSTOM ITINERARY • WA ' + waNum,
    },
    english: {
      cat: 'wisata',
      scrimTheme: 'ocean',
      frameStyle: 'clean',
      headlineFont: 'serif',
      textScale: 100,
      accentColor: '#fde68a',
      position: 'top',
      hasBotScrim: false,
      scriptTop: 'Indonesia Travel & Tour',
      headline: 'EXPLORE\nJAVA & ISLANDS',
      subMode: 'price',
      metaText: 'PRIVATE & GROUP SERVICE',
      priceText: 'FROM IDR 390K',
      priceUnit: '/ pax',
      subCaption: 'Door to Door Transport • English Guide Available • Charter Bus',
      botTag: 'BOOK NOW • WA ' + waNum,
    },
    ops_empty_leg: {
      cat: 'ops',
      scrimTheme: 'red',
      frameStyle: 'ribbon_badge',
      headlineFont: 'sans',
      textScale: 98,
      accentColor: '#fde68a',
      position: 'top',
      hasBotScrim: true,
      scriptTop: 'Flash Promo Jalur Pulang',
      headline: 'EMPTY LEG\nBIG BUS 59 SEAT',
      subMode: 'price',
      metaText: 'KHUSUS RUTE SEARAH • BESOK',
      strikePrice: 'Rp 4,5 Jt',
      priceText: 'CUMA 2,5 JT',
      priceUnit: '/ drop PP',
      promoStamp: 'EMPTY LEG',
      subCaption: 'Jetbus 3+ • Full AC • TV Karaoke • Driver Profesional',
      botTag: 'SIAPA CEPAT DIA DAPAT • WA ' + waNum,
    },
    ops_sisa_seat: {
      cat: 'ops',
      scrimTheme: 'sunset',
      frameStyle: 'bold_stripe',
      headlineFont: 'sans',
      textScale: 98,
      accentColor: '#fde68a',
      position: 'top',
      hasBotScrim: true,
      scriptTop: 'Berangkat Malam Ini / Besok',
      headline: 'FLASH SISA\nKURSI TRAVEL',
      subMode: 'price',
      metaText: 'JABODETABEK ⇄ BANDUNG / JATENG',
      strikePrice: 'Rp 280K',
      priceText: 'CUMA 210K',
      priceUnit: '/ seat',
      promoStamp: 'SISA 2 SEAT',
      subCaption: 'Jemput Depan Rumah • Full Tol • Berangkat Pasti',
      botTag: 'KUNCI KURSI SEKARANG • WA ' + waNum,
    },
    ops_hari_besar: {
      cat: 'ops',
      scrimTheme: 'emerald',
      frameStyle: 'gold_frame',
      headlineFont: 'serif',
      textScale: 96,
      accentColor: '#fde68a',
      position: 'top',
      hasBotScrim: true,
      scriptTop: 'Keluarga Besar ' + shortBrand,
      headline: 'SELAMAT HARI\nRAYA & LIBURAN',
      subMode: 'pill',
      metaText: 'SIAP MELAYANI PERJALANAN KELUARGA ANDA',
      priceText: '',
      priceUnit: '',
      promoStamp: '',
      subCaption: 'Travel 24 Jam • Sewa Bus Pariwisata • Paket Wisata Nusantara',
      botTag: 'RESERVASI JADWAL LIBURAN • WA ' + waNum,
    },
    ops_loker_crew: {
      cat: 'ops',
      scrimTheme: 'midnight',
      frameStyle: 'bold_stripe',
      headlineFont: 'sans',
      textScale: 96,
      accentColor: '#fde68a',
      position: 'top',
      hasBotScrim: true,
      scriptTop: 'Karir Bergabung Bersama Kami',
      headline: 'LOWONGAN\nDRIVER & CREW',
      subMode: 'pill',
      metaText: 'SIM B1 / B2 UMUM • PENGALAMAN PARIWISATA',
      priceText: '',
      priceUnit: '',
      promoStamp: 'HIRING NOW',
      subCaption: 'Jujur • Ramah • Hafal Rute Jawa–Bali • Siap Tugas Luar Kota',
      botTag: 'KIRIM CV / LAMARAN KE WA ' + waNum,
    },
  };

  const SCHEDULE_OPS_PRESETS = {
    sisa_seat: {
      badge: 'FLASH SISA KURSI',
      scriptTop: 'Berangkat Malam Ini / Besok',
      title: 'SISA SEAT TRAVEL HARI INI',
      duration: 'JEMPUT DEPAN RUMAH • VIA TOL',
      strikePrice: 'Rp 280K',
      priceLine: 'PROMO MULAI 210K',
      promoStamp: 'SISA 2 SEAT',
      cardHeading: 'KEBERANGKATAN TERDEKAT HARI INI',
      rowsText: [
        'Jakarta → Bandung (19:00) | Rp 210K | Sisa 2 Seat',
        'Tangerang → Bandung (20:00) | Rp 220K | Sisa 3 Seat',
        'Bekasi → Yogyakarta (19:00) | Rp 340K | Sisa 2 Seat',
        'Depok → Solo / Klaten (19:00) | Rp 350K | Sisa 1 Seat',
      ].join('\n'),
      metaLabel1: 'AREA JEMPUT',
      meetingPoint: 'Jabodetabek (Langsung Jemput Alamat Rumah)',
      metaLabel2: 'INFO CEPAT',
      facilities: 'Langsung Berangkat • Full AC • Driver Berpengalaman',
    },
    empty_leg: {
      badge: 'PROMO EMPTY LEG',
      scriptTop: 'Khusus Jalur Searah / Pulang',
      title: 'BUS PULANG KOSONG (HEMAT)',
      duration: 'BIG BUS 59 SEAT • MEDIUM BUS 31 SEAT',
      strikePrice: 'Rp 4,5 Jt',
      priceLine: 'MULAI Rp 2,5 JT / DROP',
      promoStamp: 'EMPTY LEG',
      cardHeading: 'JADWAL BUS EMPTY LEG TERSEDIA',
      rowsText: [
        'Bandung → Jakarta (Besok) | Rp 2,5 Jt | Big Bus 59 Seat',
        'Jogja → Jabodetabek (Lusa) | Rp 3,8 Jt | Jetbus 3+',
        'Semarang → Bekasi | Rp 3,2 Jt | Big Bus 50 Seat',
        'Cirebon → Jakarta | Rp 2,2 Jt | Medium 31 Seat',
      ].join('\n'),
      metaLabel1: 'KETENTUAN',
      meetingPoint: 'Harga khusus penjemputan searah jalur pulang bus',
      metaLabel2: 'FASILITAS',
      facilities: 'Full AC • Reclining Seat • TV Karaoke • Bagasi Luas',
    },
    hari_besar: {
      badge: 'INFO OPERASIONAL LIBUR',
      scriptTop: 'Selamat Merayakan Hari Raya',
      title: 'LAYANAN TETAP BUKA 24 JAM',
      duration: 'TRAVEL ANTAR KOTA • SEWA BUS • WISATA',
      strikePrice: '',
      priceLine: 'SIAP ANTAR SILATURAHMI & LIBURAN',
      promoStamp: '',
      cardHeading: 'LAYANAN YANG TERSEDIA SELAMA LIBURAN',
      rowsText: [
        'Travel Door to Door | Reguler Harian | Berangkat Pagi–Malam',
        'Carter Drop Keluarga | Avanza / Hiace | Bebas Pilih Jam',
        'Sewa Bus Pariwisata | 31–59 Seat | Rombongan & Halal Bihalal',
        'Paket Wisata Keluarga | Open & Private | All-In Nyaman',
      ].join('\n'),
      metaLabel1: 'RESERVASI',
      meetingPoint: 'Pesan jauh hari untuk memastikan ketersediaan unit',
      metaLabel2: 'KONTAK ADMIN',
      facilities: 'Pelayanan Ramah 24 Jam via WhatsApp ' + waNum,
    },
    loker_crew: {
      badge: 'OPEN RECRUITMENT',
      scriptTop: 'Bergabung Bersama Tim Kami',
      title: 'LOWONGAN DRIVER & CREW',
      duration: 'ARMADA TRAVEL HIACE & BUS PARIWISATA',
      strikePrice: '',
      priceLine: 'PENEMPATAN JABODETABEK & SEKITARNYA',
      promoStamp: 'HIRING NOW',
      cardHeading: 'POSISI & KUALIFIKASI YANG DIBUTUHKAN',
      rowsText: [
        'Driver Big Bus 59 Seat | SIM B2 Umum | Pengalaman Jawa–Bali',
        'Driver Medium Bus / Elf | SIM B1 Umum | Rapi, Sabar & Ramah',
        'Driver Travel Hiace/Innova | SIM A / B1 | Paham Rute Tol & Kota',
        'Helper / Kenek Bus | Jujur & Rajin | Merawat Kebersihan Unit',
      ].join('\n'),
      metaLabel1: 'BENEFIT',
      meetingPoint: 'Uang Jalan Jelas • Premi Trip • Lingkungan Kerja Kekeluargaan',
      metaLabel2: 'CARA DAFTAR',
      facilities: 'Kirim Foto SIM, KTP & Pengalaman Kerja via WA ' + waNum,
    },
  };

  const VIBRANT_THEMES = ['tropical_glass', 'tropical_split', 'flyer_story'];

  const SCHEDULE_VIBRANT_PRESETS = {
    pulau_glass: {
      theme: 'tropical_glass',
      ratio: '4:5',
      brandColor: '#059669',
      badge: 'OPENTRIP',
      duration: '2D1N',
      title: 'PULAU PARI',
      scriptTop: 'Kepulauan Seribu',
      opt1Title: 'VIA ANGKE',
      opt1Sub: 'Kapal Fery Tradisional',
      opt1Price: 'Rp 390.000',
      opt2Title: 'VIA SPEEDBOAT',
      opt2Sub: 'Pelabuhan Marina / Sunda',
      opt2Price: 'Rp 800.000',
      seasonalBanner: '',
      promoStamp: '',
      strikePrice: '',
      priceLine: 'MULAI Rp 390.000 / ORANG',
      cardHeading: 'DESTINASI & KEBERANGKATAN',
      rowsText: [
        'Pantai Pasir Perawan | Spot Favorit',
        'Snorkeling 3 Spot | Foto Underwater',
        'Bintang Rama & Lipi | Explore Pulau',
        'Sunset Pantai Kresek | BBQ Malam',
        'Homestay AC + Makan 3x | Full Include',
      ].join('\n'),
      metaLabel1: 'MEETING POINT',
      meetingPoint: 'Start Pelabuhan Angke, JKT | Start Dermaga Marina Speedboat',
      metaLabel2: 'INCLUDE',
      facilities: 'Kapal PP • Homestay AC • Makan 3x • Snorkeling • Tour Guide',
      footerCta: 'BOOK NOW',
      socialIg: '@' + brandHandle,
      socialTiktok: '@' + brandHandle,
    },
    pulau_split: {
      theme: 'tropical_split',
      ratio: '4:5',
      brandColor: '#db2777',
      badge: 'OPENTRIP',
      duration: '2 HARI 1 MALAM | 2D1N',
      title: 'PULAU TIDUNG',
      scriptTop: 'Kepulauan Seribu',
      opt1Title: 'VIA ANGKE',
      opt1Sub: 'Kapal Fery Tradisional',
      opt1Price: 'Rp 370.000',
      opt2Title: 'VIA SPEEDBOAT',
      opt2Sub: 'Pelabuhan Marina / Sunda',
      opt2Price: 'Rp 800.000',
      seasonalBanner: '',
      promoStamp: '',
      strikePrice: '',
      priceLine: 'MULAI Rp 370.000 / ORANG',
      cardHeading: 'DESTINASI FAVORIT',
      rowsText: [
        'Jembatan Cinta & Saung Cemara | Spot Foto',
        'Snorkeling Perairan Tidung Kecil | Full Alat',
        'Tidung Kecil & Banana Boat | Seru Bareng',
        'Sepeda Keliling Pulau | Sunset Barat',
        'Homestay AC + Makan 3x + BBQ | All In',
      ].join('\n'),
      metaLabel1: 'MEETING POINT',
      meetingPoint: 'Start Pelabuhan Kali Adem, Angke | Start Dermaga Marina / Sunda',
      metaLabel2: 'INCLUDE',
      facilities: 'Kapal PP • Homestay AC • Makan 3x • Sepeda • Snorkeling • Dokumentasi',
      footerCta: 'BOOK NOW',
      socialIg: '@' + brandHandle,
      socialTiktok: '@' + brandHandle,
    },
    story_liburan: {
      theme: 'flyer_story',
      ratio: '9:16',
      brandColor: '#059669',
      badge: 'OPEN TRIP',
      duration: '2 HARI 1 MALAM',
      title: 'Pulau Pari',
      scriptTop: 'Kepulauan Seribu, Jakarta',
      opt1Title: 'PELABUHAN ANGKE',
      opt1Sub: 'Kapal Tradisional PP',
      opt1Price: 'Rp 390.000/orang',
      opt2Title: 'DERMAGA SPEEDBOAT',
      opt2Sub: 'Marina Ancol / Sunda Kelapa',
      opt2Price: 'Rp 800.000/orang',
      seasonalBanner: 'Liburan Natal & Tahun Baru',
      promoStamp: '',
      strikePrice: '',
      priceLine: 'MULAI Rp 390.000 / ORANG',
      cardHeading: 'DESTINASI FAVORIT',
      rowsText: [
        'Pulau Dolphin / Bintang Rama',
        'Pantai Pasir Perawan',
        'Snorkeling Spot Terumbu Karang',
        'Bukit Matahari & Pulau Tikus',
        'Sunset & BBQ Pantai Malam',
      ].join('\n'),
      metaLabel1: 'JADWAL',
      meetingPoint: 'Setiap Kamis – Jumat | Setiap Sabtu – Minggu',
      metaLabel2: 'INCLUDE',
      facilities: 'Kapal PP, Homestay AC, Makan 3x, Snorkeling, Guide',
      footerCta: 'BOOK NOW',
      socialIg: '@' + brandHandle,
      socialTiktok: '@' + brandHandle,
    },
    travel_dual: {
      theme: 'tropical_split',
      ratio: '4:5',
      brandColor: '#0284c7',
      badge: 'TRAVEL EKSEKUTIF',
      duration: 'BERANGKAT TIAP HARI',
      title: 'JKT – BANDUNG',
      scriptTop: 'Door to Door Via Tol',
      opt1Title: 'TRAVEL REGULER',
      opt1Sub: 'Harga Per Kursi (Hiace)',
      opt1Price: 'Rp 250.000',
      opt2Title: 'CARTER DROP',
      opt2Sub: 'Private 1 Mobil (Max 6 Pax)',
      opt2Price: 'Rp 1.250.000',
      seasonalBanner: '',
      promoStamp: '',
      strikePrice: '',
      priceLine: 'MULAI Rp 250.000 / SEAT',
      cardHeading: 'LAYANAN & KEUNGGULAN TRAVEL',
      rowsText: [
        'Jemput Langsung Depan Rumah',
        'Full Tol Cipularang • Cepat & Aman',
        'Armada Hiace Premio & Innova Reborn',
        '9x Jadwal Pagi – Siang – Malam',
        'Gratis Bagasi Standar & Charger USB',
      ].join('\n'),
      metaLabel1: 'TITIK JEMPUT',
      meetingPoint: 'Start Jabodetabek (Door to Door) | Tujuan Bandung Kota & Cimahi',
      metaLabel2: 'FASILITAS',
      facilities: 'Full AC • Reclining Seat • Audio/Charger • Driver Berpengalaman',
      footerCta: 'BOOK NOW',
      socialIg: '@' + brandHandle,
      socialTiktok: '@' + brandHandle,
    },
    bus_dual: {
      theme: 'tropical_glass',
      ratio: '4:5',
      brandColor: '#059669',
      badge: 'SEWA BUS',
      duration: 'JAWA & BALI',
      title: 'PARIWISATA',
      scriptTop: 'Jetbus 3+ Executive Class',
      opt1Title: 'MEDIUM BUS',
      opt1Sub: 'Kapasitas 31–33 Seat AC',
      opt1Price: 'Rp 2.800.000',
      opt2Title: 'BIG BUS SHD',
      opt2Sub: 'Kapasitas 50–59 Seat Luxury',
      opt2Price: 'Rp 4.200.000',
      seasonalBanner: '',
      promoStamp: '',
      strikePrice: '',
      priceLine: 'MULAI Rp 2,8 JT / HARI',
      cardHeading: 'KEUNGGULAN ARMADA KAMI',
      rowsText: [
        'Jetbus 3+ SHD / MHD Terawat & Wangi',
        'Full AC Dingin • Reclining Seat Nyaman',
        'TV LED, Mic Karaoke & USB Charger',
        'Bagasi Bawah Luas (Cocok Rombongan)',
        'Crew Sabar, Rapi & Hafal Rute Wisata',
      ].join('\n'),
      metaLabel1: 'MELAYANI',
      meetingPoint: 'Start Jabodetabek & Sekitarnya | Study Tour • Ziarah • Outing',
      metaLabel2: 'FASILITAS',
      facilities: 'Full AC • Reclining Seat • TV Karaoke • Charger • Asuransi',
      footerCta: 'BOOK NOW',
      socialIg: '@' + brandHandle,
      socialTiktok: '@' + brandHandle,
    },
  };

  const CAROUSEL_PRESETS = {
    bus: {
      theme: 'executive_dark',
      badge: 'PO BUS PARIWISATA',
      hookTitle: 'MAU SEWA BUS\nNYAMAN UNTUK\nROMBONGAN?',
      hookSub: 'Study Tour • Ziarah • Outing Kantor • Wisata Keluarga Jawa–Bali',
      swipeText: 'GESER UNTUK PILIHAN ARMADA →',
      s2Title: 'PILIHAN ARMADA KAMI',
      s2Sub: 'Unit Bersih, Terawat & Siap Jalan Jauh',
      s2Rows: [
        'Big Bus Jetbus 3+ SHD | 59 Seat | Executive Class',
        'Big Bus Mercedes-Benz | 59 Seat | Air Suspension',
        'Big Bus HD 5 High Deck | 50 Seat | Legrest Nyaman',
        'Medium Bus Jetbus 3+ | 31 Seat | Lincah Dalam Kota',
      ].join('\n'),
      s3Title: 'KENAPA PILIH KAMI?',
      s3Sub: 'Standar Pelayanan Nyaman & Tepat Waktu',
      s3Items: [
        'AC Dingin & Kabin Wangi | Selalu dibersihkan menyeluruh sebelum berangkat',
        'TV LED, Karaoke & Charger | Perjalanan jauh tetap seru dan baterai terisi',
        'Driver & Crew Berpengalaman | Ramah, sabar, dan hafal rute wisata',
        'Legalitas & Perawatan Rutin | KIR aktif, rem & mesin dicek berkala',
      ].join('\n'),
      s4Title: 'APA KATA ROMBONGAN?',
      s4Quote: '"Busnya bersih banget, AC dingin sampai belakang, driver dan keneknya sangat membantu selama acara study tour!"',
      s4Author: 'Panitia Study Tour & Gathering — Jabodetabek',
      s4Cta: 'BOOKING JADWAL • WA ' + waNum,
      s4Note: 'Tanya harga & ketersediaan tanggal — respon cepat admin',
    },
    travel: {
      theme: 'bold_brand',
      badge: 'TRAVEL DOOR TO DOOR',
      hookTitle: 'TRAVEL ANTAR KOTA\nJEMPUT LANGSUNG\nDEPAN RUMAH!',
      hookSub: 'Berangkat Pagi–Malam • Full Tol • Tidak Perlu ke Terminal',
      swipeText: 'GESER CEK RUTE & TARIF →',
      s2Title: 'RUTE & TARIF POPULER',
      s2Sub: 'Berangkat Setiap Hari • Jabodetabek ⇄ Jawa',
      s2Rows: [
        'Jakarta - Bandung | Rp 250K | 9 Jadwal/Hari',
        'Bekasi - Yogyakarta | Rp 360K | Full Tol',
        'Tangerang - Solo | Rp 380K | Door to Door',
        'Bogor - Semarang | Rp 350K | Hiace / Elf',
      ].join('\n'),
      s3Title: 'KEUNGGULAN TRAVEL KAMI',
      s3Sub: 'Duduk Nyaman, Sampai Tujuan Lebih Cepat',
      s3Items: [
        'Jemput & Antar Alamat | Tinggal tunggu di rumah, driver menjemput sesuai jadwal',
        'Berangkat via Tol Penuh | Hemat waktu tempuh antar kota tanpa macet berlebih',
        'Reclining Seat & USB Port | Kabin lega Hiace Premio/Commuter yang nyaman',
        'Bisa Carter & Kirim Paket | Tersedia layanan carter mobil privat & paket kilat',
      ].join('\n'),
      s4Title: 'DIPERCAYA RIBUAN PENUMPANG',
      s4Quote: '"Sudah langganan naik travel ini kalau ke Bandung & Jogja. Tepat waktu, mobilnya wangi, dan dijemput langsung di depan rumah."',
      s4Author: 'Penumpang Setia Travel — Jakarta & Bandung',
      s4Cta: 'PESAN KURSI • WA ' + waNum,
      s4Note: 'Booking 24 jam — bisa bayar transfer atau QRIS resmi',
    },
    wisata: {
      theme: 'editorial_light',
      badge: 'OPEN & PRIVATE TRIP',
      hookTitle: 'LIBURAN SERU\nTANPA RIBET\nATUR TRANSPORT!',
      hookSub: 'Open Trip Weekend • Private Gathering Kantor & Keluarga',
      swipeText: 'GESER LIHAT PAKET & FASILITAS →',
      s2Title: 'PILIHAN PAKET POPULER',
      s2Sub: 'Jadwal Rutin Setiap Minggu & Custom Tanggal',
      s2Rows: [
        'Open Trip Pulau Pari 2H1M | Rp 400K | Kapal + Homestay',
        'Private Trip Rombongan | Mulai 390K | Bebas Pilih Tanggal',
        'Wisata Bandung / Lembang | All-In | Bus / HiAce PP',
        'Paket Gathering Kantor | Custom | Makan + Dokumentasi',
      ].join('\n'),
      s3Title: 'SUDAH TERMASUK FASILITAS',
      s3Sub: 'Tinggal Bawa Baju Ganti, Semua Kami Urus',
      s3Items: [
        'Transportasi PP Nyaman | Kapal cepat / Bus Pariwisata / HiAce sesuai rute',
        'Penginapan & Makan | Homestay AC bersih + makan teratur selama trip',
        'Tour Leader & Dokumentasi | Foto & video grup siap upload ke media sosial',
        'Itinerary Fleksibel | Cocok untuk keluarga, komunitas, maupun kantor',
      ].join('\n'),
      s4Title: 'TESTIMONI PESERTA TRIP',
      s4Quote: '"Tour leadernya asik, dokumentasinya rapi banget, jadwal teratur dan harganya ramah di kantong rombongan!"',
      s4Author: 'Peserta Open Trip & Gathering',
      s4Cta: 'AMANKAN SEAT • WA ' + waNum,
      s4Note: 'Tersedia paket custom khusus instansi & sekolah',
    },
  };

  const REKAP_PRESETS = {
    bus_unit: {
      layout: 'opsi_c',
      bigNum: '59',
      unitWord: 'Seat',
      weekBadge: 'ARMADA READY',
      eyebrow: 'SHOWCASE UNIT BUS PARIWISATA',
      tripSub: 'BIG BUS PARIWISATA ' + shortBrand,
      locationTag: 'Adiputro Jetbus 3+ • Mercedes-Benz',
      specChips: 'Full AC | Reclining Seat | Karaoke & TV | USB Charger',
      footerSub: 'Sewa Big Bus 59 Seat & Medium Bus 31 Seat',
      footerCta: 'Booking Jadwal? Hubungi ' + waNum,
    },
    bus_rekap: {
      layout: 'opsi_a',
      bigNum: '45+',
      unitWord: 'Trip Bus',
      weekBadge: 'MINGGU LALU',
      eyebrow: 'REKAP KEBERANGKATAN PO BUS',
      tripSub: 'SEWA BUS PARIWISATA ' + shortBrand,
      locationTag: 'Jawa • Bali • Sumatera • Jabodetabek',
      specChips: 'Big Bus 59 Seat | Medium Bus 31 Seat | Kru Profesional | Full AC',
      footerSub: 'Study Tour • Ziarah • Outing Kantor • Gathering',
      footerCta: 'Rencanakan perjalananmu bersama kami!',
    },
    travel_rekap: {
      layout: 'opsi_a',
      bigNum: '250+',
      unitWord: 'Penumpang',
      weekBadge: 'MINGGU LALU',
      eyebrow: 'REKAP TRAVEL ANTAR KOTA',
      tripSub: 'TRAVEL DOOR TO DOOR ' + shortBrand,
      locationTag: 'Jabodetabek ⇄ Jawa Barat & Jateng',
      specChips: 'Door to Door | Via Tol | Berangkat Tiap Hari | Hiace & Elf',
      footerSub: 'Travel Reguler • Carter Drop • Kirim Paket',
      footerCta: 'Berangkat hari ini? Pesan sekarang!',
    },
    travel_unit: {
      layout: 'opsi_c',
      bigNum: '14',
      unitWord: 'Seat VIP',
      weekBadge: 'UNIT TRAVEL',
      eyebrow: 'ARMADA TRAVEL EKSEKUTIF',
      tripSub: 'HIACE PREMIO & COMMUTER ' + shortBrand,
      locationTag: 'Jemput Depan Rumah • Via Tol Penuh',
      specChips: 'Captain / Recline Seat | Full AC Dingin | USB Charger | Bagasi Luas',
      footerSub: 'Travel Antar Kota & Carter Drop 24 Jam',
      footerCta: 'Reservasi Kursi • WA ' + waNum,
    },
    wisata_rekap: {
      layout: 'opsi_a',
      bigNum: '120+',
      unitWord: 'Peserta',
      weekBadge: 'MINGGU LALU',
      eyebrow: 'REKAP TRIP MINGGU LALU',
      tripSub: 'OPEN & PRIVATE TRIP ' + shortBrand,
      locationTag: 'Pulau Pari • Kepulauan Seribu',
      specChips: 'Kapal PP | Homestay AC | Snorkeling | Dokumentasi',
      footerSub: 'Open Trip • Private Trip • Gathering',
      footerCta: 'Ada kamu di sini? Yuk, absen!',
    },
    testimoni: {
      layout: 'opsi_e',
      bigNum: '5.0',
      unitWord: 'Rating',
      weekBadge: 'TESTIMONI',
      eyebrow: 'APA KATA PELANGGAN KAMI',
      tripSub: 'KEPERCAYAAN ROMBONGAN & PENUMPANG',
      locationTag: 'Rombongan 2026',
      quote: '"Armada sangat bersih, AC dingin, driver dan crew ramah serta tepat waktu sepanjang perjalanan. Pasti order lagi untuk trip berikutnya!"',
      quoteAuthor: 'Ibu Rina & Rombongan Gathering — Jakarta',
      footerSub: 'Travel • Sewa Bus Pariwisata • Paket Wisata',
      footerCta: 'Yuk jadwalkan perjalananmu! WA ' + waNum,
    },
  };

  const SCRIM_THEMES = {
    ocean: {
      name: 'Ocean Dark',
      c0: 'rgba(6,24,34,0.84)',
      c1: 'rgba(6,24,34,0.62)',
      c2: 'rgba(6,24,34,0)',
      bot: 'rgba(6,24,34,0.75)',
      previewBg: '#0c4a6e',
    },
    red: {
      name: 'Crimson',
      c0: 'rgba(74,21,20,0.92)',
      c1: 'rgba(125,43,39,0.72)',
      c2: 'rgba(125,43,39,0)',
      bot: 'rgba(15,23,42,0.75)',
      previewBg: '#1e293b',
    },
    emerald: {
      name: 'Emerald',
      c0: 'rgba(6,44,34,0.92)',
      c1: 'rgba(6,78,59,0.68)',
      c2: 'rgba(6,78,59,0)',
      bot: 'rgba(6,44,34,0.78)',
      previewBg: '#064e3b',
    },
    midnight: {
      name: 'Midnight',
      c0: 'rgba(15,23,42,0.92)',
      c1: 'rgba(30,41,59,0.70)',
      c2: 'rgba(15,23,42,0)',
      bot: 'rgba(15,23,42,0.78)',
      previewBg: '#0f172a',
    },
    carbon: {
      name: 'Carbon',
      c0: 'rgba(10,10,14,0.94)',
      c1: 'rgba(24,24,30,0.72)',
      c2: 'rgba(10,10,14,0)',
      bot: 'rgba(10,10,14,0.82)',
      previewBg: '#18181b',
    },
    royal: {
      name: 'Royal Blue',
      c0: 'rgba(15,39,92,0.92)',
      c1: 'rgba(29,78,216,0.64)',
      c2: 'rgba(15,39,92,0)',
      bot: 'rgba(15,23,42,0.78)',
      previewBg: '#1e3a8a',
    },
    sunset: {
      name: 'Sunset Amber',
      c0: 'rgba(69,26,3,0.92)',
      c1: 'rgba(146,64,14,0.68)',
      c2: 'rgba(69,26,3,0)',
      bot: 'rgba(28,25,23,0.78)',
      previewBg: '#451a03',
    },
  };

  function defaultState() {
    const defTwKey = DEFAULT_VERTICAL === 'bus'
      ? 'bus_pariwisata'
      : (DEFAULT_VERTICAL === 'travel' ? 'travel_d2d' : 'open_trip');
    const twPresetObj = TWIBBON_PRESETS[defTwKey];

    const defRkPreset = DEFAULT_VERTICAL === 'bus'
      ? REKAP_PRESETS.bus_unit
      : (DEFAULT_VERTICAL === 'travel' ? REKAP_PRESETS.travel_rekap : REKAP_PRESETS.wisata_rekap);

    let scDef;
    if (DEFAULT_VERTICAL === 'bus') {
      scDef = {
        theme: 'dark_gold',
        ratio: '4:5',
        sourceTab: 'fleet',
        badge: 'PO BUS PARIWISATA',
        scriptTop: 'Armada Nyaman & Terawat',
        title: 'SEWA BUS PARIWISATA',
        duration: 'BIG BUS 50–59 SEAT • MEDIUM BUS 31 SEAT',
        strikePrice: '',
        priceLine: 'ARMADA TERAWAT • CREW PROFESIONAL',
        promoStamp: '',
        showSafeZone: false,
        opt1Title: 'MEDIUM BUS',
        opt1Sub: 'Kapasitas 31–33 Seat AC',
        opt1Price: 'Rp 2.800.000',
        opt2Title: 'BIG BUS SHD',
        opt2Sub: 'Kapasitas 50–59 Seat Luxury',
        opt2Price: 'Rp 4.200.000',
        seasonalBanner: '',
        socialIg: '@' + brandHandle,
        socialTiktok: '@' + brandHandle,
        cardHeading: 'PILIHAN ARMADA BUS READY',
        rowsText: [
          'Big Bus Jetbus 3+ | 59 Seat | 21 Unit',
          'Big Bus Mercedes-Benz | 59 Seat | 6 Unit',
          'Big Bus HD 5 High Deck | 50 Seat | 1 Unit',
          'Medium Bus Jetbus 3+ | 31 Seat | 3 Unit',
        ].join('\n'),
        metaLabel1: 'LAYANAN',
        meetingPoint: 'Start Jabodetabek & Sekitarnya | Study Tour • Ziarah • Gathering',
        metaLabel2: 'FASILITAS',
        facilities: 'Full AC • Reclining Seat • TV LED & Karaoke • USB Charger • Bagasi Luas',
        footerCta: 'Booking & Penawaran • WA ' + waNum,
        footerSocial: '@' + brandHandle + (brandWebsite ? ' • ' + brandWebsite : ''),
        brandColor: cfg.brand_color || '#065f46',
        focusY: 55,
      };
    } else if (DEFAULT_VERTICAL === 'travel') {
      scDef = {
        theme: 'promo_bold',
        ratio: '4:5',
        sourceTab: 'travel',
        badge: 'TRAVEL DOOR TO DOOR',
        scriptTop: 'Berangkat Setiap Hari',
        title: 'TRAVEL ANTAR KOTA',
        duration: 'JEMPUT DEPAN RUMAH • VIA TOL',
        strikePrice: '',
        priceLine: 'MULAI 230K / SEAT',
        promoStamp: '',
        showSafeZone: false,
        opt1Title: 'TRAVEL REGULER',
        opt1Sub: 'Tarif Per Kursi (Hiace)',
        opt1Price: 'Rp 250.000',
        opt2Title: 'CARTER DROP',
        opt2Sub: 'Private 1 Mobil Antar Alamat',
        opt2Price: 'Rp 1.250.000',
        seasonalBanner: '',
        socialIg: '@' + brandHandle,
        socialTiktok: '@' + brandHandle,
        cardHeading: 'DAFTAR RUTE & TARIF POPULER',
        rowsText: [
          'Jakarta - Bandung | Rp 250K | 9 Jadwal/Hari',
          'Bekasi - Yogyakarta | Rp 360K | 9 Jadwal/Hari',
          'Tangerang - Solo | Rp 380K | 9 Jadwal/Hari',
          'Bogor - Semarang | Rp 350K | 9 Jadwal/Hari',
        ].join('\n'),
        metaLabel1: 'AREA JEMPUT',
        meetingPoint: 'Start Jabodetabek (Door to Door) | Jawa Barat • Jateng • Jatim',
        metaLabel2: 'FASILITAS',
        facilities: 'Full AC • Reclining Seat • Audio/Charger • Driver Berpengalaman',
        footerCta: 'Pesan Kursi Sekarang • WA ' + waNum,
        footerSocial: '@' + brandHandle + (brandWebsite ? ' • ' + brandWebsite : ''),
        brandColor: cfg.brand_color || '#9E3F3B',
        focusY: 55,
      };
    } else {
      scDef = {
        theme: 'clean_light',
        ratio: '4:5',
        sourceTab: 'tour',
        badge: 'JADWAL OPEN TRIP',
        scriptTop: 'Open Trip & Private',
        title: 'WISATA NUSANTARA',
        duration: '2 HARI 1 MALAM',
        strikePrice: '',
        priceLine: 'MULAI 400K / ORANG',
        promoStamp: '',
        showSafeZone: false,
        opt1Title: 'VIA ANGKE',
        opt1Sub: 'Kapal Fery Tradisional',
        opt1Price: 'Rp 390.000',
        opt2Title: 'VIA SPEEDBOAT',
        opt2Sub: 'Pelabuhan Marina / Sunda',
        opt2Price: 'Rp 800.000',
        seasonalBanner: '',
        socialIg: '@' + brandHandle,
        socialTiktok: '@' + brandHandle,
        cardHeading: 'KEBERANGKATAN & DAFTAR HARGA',
        rowsText: [
          'Pulau Pari 2H1M | Rp 400K | Open Trip',
          'Travel Jakarta - Bandung | Rp 250K | 9 Jadwal/Hari',
          'Big Bus Jetbus 3+ | 59 Seat | Pariwisata Ready',
          'Hiace Premio VIP | 11–14 Seat | Carter & Travel',
        ].join('\n'),
        metaLabel1: 'LAYANAN',
        meetingPoint: 'Start Pelabuhan Angke, JKT | Start Dermaga Marina Speedboat',
        metaLabel2: 'INCLUDE',
        facilities: 'Transport Nyaman • Penginapan/Tour • Makan • Dokumentasi • Asuransi',
        footerCta: 'Booking Seat Sekarang • WA ' + waNum,
        footerSocial: '@' + brandHandle + (brandWebsite ? ' • ' + brandWebsite : ''),
        brandColor: cfg.brand_color || '#9E3F3B',
        focusY: 55,
      };
    }

    const defCrPreset = CAROUSEL_PRESETS[DEFAULT_VERTICAL] || CAROUSEL_PRESETS.wisata;

    return {
      mode: 'twibbon',
      twPreset: defTwKey,
      twCatFilter: 'all',
      captionVertical: 'auto',
      tw: {
        scrimTheme: twPresetObj.scrimTheme,
        frameStyle: twPresetObj.frameStyle,
        headlineFont: twPresetObj.headlineFont,
        textScale: twPresetObj.textScale,
        accentColor: twPresetObj.accentColor,
        position: twPresetObj.position,
        hasBotScrim: twPresetObj.hasBotScrim,
        showSafeZone: false,
        logoMode: 'white',
        watermark: brandHandle,
        scriptTop: twPresetObj.scriptTop,
        headline: twPresetObj.headline,
        subMode: twPresetObj.subMode,
        metaText: twPresetObj.metaText,
        strikePrice: twPresetObj.strikePrice || '',
        priceText: twPresetObj.priceText,
        priceUnit: twPresetObj.priceUnit,
        promoStamp: twPresetObj.promoStamp || '',
        subCaption: twPresetObj.subCaption,
        botTag: twPresetObj.botTag,
        pillColor: cfg.brand_color || '#9E3F3B',
        focusY: 50,
        zoom: 100,
      },
      rk: {
        layout: defRkPreset.layout,
        ratio: '4:5',
        bigNum: defRkPreset.bigNum,
        unitWord: defRkPreset.unitWord,
        weekBadge: defRkPreset.weekBadge,
        eyebrow: defRkPreset.eyebrow,
        tripSub: defRkPreset.tripSub,
        locationTag: defRkPreset.locationTag,
        specChips: defRkPreset.specChips,
        quote: REKAP_PRESETS.testimoni.quote,
        quoteAuthor: REKAP_PRESETS.testimoni.quoteAuthor,
        footerName: brandNameFull,
        footerSub: defRkPreset.footerSub,
        footerCta: defRkPreset.footerCta,
        footerSocial: '@' + brandHandle + (brandWebsite ? ' • ' + brandWebsite : ''),
        brandColor: cfg.brand_color || '#9E3F3B',
        focusY: [55, 50, 50, 50, 50],
      },
      sc: scDef,
      cr: Object.assign({
        slideIdx: 0,
        ratio: '4:5',
        brandColor: cfg.brand_color || '#9E3F3B',
        focusY: 50,
      }, defCrPreset),
    };
  }

  function loadState() {
    const def = defaultState();
    try {
      const raw = localStorage.getItem(STORAGE_KEY);
      if (!raw) return def;
      const saved = JSON.parse(raw);
      const validMode = ['twibbon', 'rekap', 'schedule', 'carousel'].includes(saved.mode) ? saved.mode : 'twibbon';
      return {
        mode: validMode,
        twPreset: saved.twPreset || def.twPreset,
        twCatFilter: saved.twCatFilter || 'all',
        captionVertical: saved.captionVertical || 'auto',
        tw: Object.assign({}, def.tw, saved.tw || {}),
        rk: Object.assign({}, def.rk, saved.rk || {}, {
          focusY: Array.isArray(saved.rk?.focusY) && saved.rk.focusY.length === 5 ? saved.rk.focusY : def.rk.focusY,
        }),
        sc: Object.assign({}, def.sc, saved.sc || {}),
        cr: Object.assign({}, def.cr, saved.cr || {}),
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

  // Runtime assets (tidak disimpan di localStorage)
  let logoImg = null;
  let logoWhiteCanvas = null;
  let twBgImg = null;
  let scBgImg = null;
  let crCoverImg = null;
  const rkImgs = [null, null, null, null, null];
  let toursCache = [];
  let travelCache = { origin_cities: [], routes: [] };
  let fleetCache = { total_units: 0, groups: [], categories: [] };
  let sourcesLoaded = false;
  let dbPresetsCache = [];
  let captionDirty = false;

  const canvas = document.getElementById('csCanvas');
  if (!canvas) return;
  const ctx = canvas.getContext('2d');

  // =========================================================================
  // HELPERS
  // =========================================================================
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
      grad.addColorStop(0, '#0f2942');
      grad.addColorStop(0.55, '#0c4a6e');
      grad.addColorStop(1, '#065f46');
    } else {
      grad.addColorStop(0, '#cbd5e1');
      grad.addColorStop(1, '#e2e8f0');
    }
    c.fillStyle = grad;
    c.fillRect(x, y, w, h);

    if (dark) {
      c.fillStyle = 'rgba(255,255,255,0.06)';
      c.beginPath();
      c.arc(x + w * 0.8, y + h * 0.85, w * 0.34, 0, Math.PI * 2);
      c.fill();
    }

    c.fillStyle = dark ? 'rgba(255,255,255,0.72)' : 'rgba(51,65,85,0.68)';
    c.font = '600 21px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    c.textAlign = 'center';
    c.textBaseline = 'middle';
    c.fillText(label, x + w / 2, y + h / 2, Math.max(80, w - 32));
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

  function wrapTextLines(c, text, maxW, maxLines = 4) {
    const words = String(text || '').trim().split(/\s+/).filter(Boolean);
    if (!words.length) return [];
    const lines = [];
    let cur = '';
    for (const w of words) {
      const test = cur ? cur + ' ' + w : w;
      if (c.measureText(test).width > maxW && cur) {
        lines.push(cur);
        cur = w;
        if (lines.length >= maxLines - 1) {
          // gabungkan sisa kata ke baris terakhir bila perlu
          continue;
        }
      } else {
        cur = test;
      }
    }
    if (cur) lines.push(cur);
    if (lines.length > maxLines) {
      lines.length = maxLines;
    }
    return lines;
  }

  function drawFooterBrandBar(W, footY, footH, brandHex, nameStr, ctaStr, socialStr) {
    const fGrad = ctx.createLinearGradient(0, footY, W, footY);
    fGrad.addColorStop(0, shadeHex(brandHex, -8));
    fGrad.addColorStop(0.55, brandHex);
    fGrad.addColorStop(1, shadeHex(brandHex, 6));
    ctx.fillStyle = fGrad;
    ctx.fillRect(0, footY, W, footH);

    ctx.save();
    let fx = 44;
    if (logoWhiteCanvas) {
      drawLogoContain(ctx, logoWhiteCanvas, fx, footY + (footH - 46) / 2, 46, 46);
      fx += 62;
    }
    ctx.textAlign = 'left';
    ctx.textBaseline = 'top';
    ctx.fillStyle = '#ffffff';
    ctx.font = '800 21px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillText(String(nameStr || ''), fx, footY + Math.round(footH * 0.25), W * 0.45);
    ctx.fillStyle = '#fde68a';
    ctx.font = '700 16px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillText(String(ctaStr || ''), fx, footY + Math.round(footH * 0.56), W * 0.46);

    ctx.textAlign = 'right';
    ctx.fillStyle = '#ffffff';
    ctx.font = '700 17px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillText(String(socialStr || ''), W - 44, footY + Math.round(footH * 0.41), W * 0.44);
    ctx.restore();
  }

  function drawPromoStamp(W, text, brandHex, accentHex, topOffset = 88) {
    const label = String(text || '').trim().toUpperCase();
    if (!label) return;
    ctx.save();
    ctx.font = '900 21px "Montserrat", "Plus Jakarta Sans", sans-serif';
    const bw = Math.min(340, Math.max(170, ctx.measureText(label).width + 44));
    const bh = 46;
    const cx = W - 135;
    const cy = topOffset + 32;
    ctx.translate(cx, cy);
    ctx.rotate(0.14);
    ctx.shadowColor = 'rgba(0,0,0,0.42)';
    ctx.shadowBlur = 16;
    ctx.shadowOffsetY = 6;
    ctx.fillStyle = '#dc2626';
    roundRectPath(ctx, -bw / 2, -bh / 2, bw, bh, 12);
    ctx.fill();
    ctx.shadowColor = 'transparent';
    ctx.strokeStyle = accentHex || '#fde68a';
    ctx.lineWidth = 2.5;
    ctx.stroke();
    ctx.fillStyle = '#ffffff';
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.fillText(label, 0, 1, bw - 20);
    ctx.restore();
  }

  function drawSafeZoneOverlay(W, H) {
    if (H !== 1920) return;
    ctx.save();
    ctx.fillStyle = 'rgba(239, 68, 68, 0.22)';
    ctx.fillRect(0, 0, W, 140);
    ctx.fillRect(W - 150, 960, 150, 620);
    ctx.fillRect(0, H - 310, W, 310);

    ctx.strokeStyle = 'rgba(253, 224, 71, 0.9)';
    ctx.lineWidth = 3;
    ctx.setLineDash([14, 10]);
    ctx.strokeRect(42, 140, W - 196, H - 450);

    ctx.setLineDash([]);
    ctx.fillStyle = 'rgba(15, 23, 42, 0.85)';
    roundRectPath(ctx, 56, 48, 560, 44, 10);
    ctx.fill();
    ctx.fillStyle = '#fde047';
    ctx.font = '800 18px "Plus Jakarta Sans", sans-serif';
    ctx.textAlign = 'left';
    ctx.textBaseline = 'middle';
    ctx.fillText('SAFE-ZONE PREVIEW (TIDAK IKUT DI-DOWNLOAD)', 76, 70);

    ctx.fillStyle = '#fecaca';
    ctx.font = '700 18px "Plus Jakarta Sans", sans-serif';
    ctx.textAlign = 'center';
    ctx.fillText('Area Caption / Tombol Bawah Reels & TikTok', W / 2, H - 150);
    ctx.restore();
  }

  // =========================================================================
  // CANVAS 2D VECTOR HELPERS FOR VIBRANT DUAL-PRICE FLYERS
  // =========================================================================
  function drawBrushRibbon(c, cx, cy, w, h, fillColor, tiltRad = -0.04) {
    c.save();
    c.translate(cx, cy);
    c.rotate(tiltRad);
    c.fillStyle = fillColor;
    c.beginPath();
    c.moveTo(-w * 0.48, -h * 0.36);
    c.bezierCurveTo(-w * 0.16, -h * 0.56, w * 0.18, -h * 0.48, w * 0.49, -h * 0.28);
    c.bezierCurveTo(w * 0.54, -h * 0.04, w * 0.51, h * 0.26, w * 0.46, h * 0.40);
    c.bezierCurveTo(w * 0.14, h * 0.54, -w * 0.22, h * 0.48, -w * 0.49, h * 0.34);
    c.bezierCurveTo(-w * 0.55, h * 0.08, -w * 0.52, -h * 0.16, -w * 0.48, -h * 0.36);
    c.closePath();
    c.fill();
    // Accent bristle streaks on edges
    c.globalAlpha = 0.42;
    roundRectPath(c, -w * 0.44, -h * 0.48, w * 0.32, h * 0.14, 999);
    c.fill();
    roundRectPath(c, w * 0.14, h * 0.36, w * 0.30, h * 0.13, 999);
    c.fill();
    c.restore();
  }

  function drawOutlinedText(c, text, x, y, maxW, fillColor, strokeColor, strokeW, shadowColor = 'rgba(0,0,0,0.28)') {
    c.save();
    c.lineJoin = 'round';
    c.lineCap = 'round';
    c.miterLimit = 2;
    if (shadowColor && shadowColor !== 'transparent') {
      c.shadowColor = shadowColor;
      c.shadowBlur = 16;
      c.shadowOffsetY = 6;
    }
    c.lineWidth = strokeW;
    c.strokeStyle = strokeColor;
    c.strokeText(text, x, y, maxW);
    c.shadowColor = 'transparent';
    c.fillStyle = fillColor;
    c.fillText(text, x, y, maxW);
    c.restore();
  }

  function drawSocialVectorIcon(c, kind, cx, cy, r, bgColor, fgColor = '#ffffff') {
    c.save();
    if (bgColor) {
      c.fillStyle = bgColor;
      c.beginPath();
      c.arc(cx, cy, r, 0, Math.PI * 2);
      c.fill();
    }
    c.strokeStyle = fgColor;
    c.fillStyle = fgColor;
    c.lineWidth = Math.max(1.8, r * 0.14);
    c.lineCap = 'round';
    c.lineJoin = 'round';

    if (kind === 'wa') {
      c.beginPath();
      c.arc(cx, cy - r * 0.04, r * 0.52, 0.35 * Math.PI, 2.15 * Math.PI);
      c.lineTo(cx - r * 0.44, cy + r * 0.52);
      c.closePath();
      c.stroke();
      c.beginPath();
      c.arc(cx, cy - r * 0.02, r * 0.22, Math.PI * 0.9, Math.PI * 1.9);
      c.stroke();
    } else if (kind === 'ig') {
      const s = r * 0.95;
      roundRectPath(c, cx - s / 2, cy - s / 2, s, s, s * 0.28);
      c.stroke();
      c.beginPath();
      c.arc(cx, cy, s * 0.23, 0, Math.PI * 2);
      c.stroke();
      c.beginPath();
      c.arc(cx + s * 0.25, cy - s * 0.25, s * 0.07, 0, Math.PI * 2);
      c.fill();
    } else if (kind === 'tiktok') {
      c.beginPath();
      c.moveTo(cx + r * 0.06, cy - r * 0.46);
      c.lineTo(cx + r * 0.06, cy + r * 0.24);
      c.arc(cx - r * 0.14, cy + r * 0.24, r * 0.20, 0, Math.PI * 1.5, false);
      c.stroke();
      c.beginPath();
      c.moveTo(cx + r * 0.06, cy - r * 0.46);
      c.quadraticCurveTo(cx + r * 0.24, cy - r * 0.16, cx + r * 0.42, cy - r * 0.18);
      c.stroke();
    } else if (kind === 'pin') {
      c.beginPath();
      c.arc(cx, cy - r * 0.16, r * 0.38, Math.PI * 0.85, Math.PI * 2.15);
      c.lineTo(cx, cy + r * 0.56);
      c.closePath();
      c.fill();
      c.fillStyle = bgColor || '#ffffff';
      c.beginPath();
      c.arc(cx, cy - r * 0.16, r * 0.15, 0, Math.PI * 2);
      c.fill();
    } else if (kind === 'check') {
      c.beginPath();
      c.moveTo(cx - r * 0.42, cy + r * 0.02);
      c.lineTo(cx - r * 0.12, cy + r * 0.34);
      c.lineTo(cx + r * 0.44, cy - r * 0.32);
      c.stroke();
    }
    c.restore();
  }

  function drawWaveBand(c, W, H, waveTopY, colorPrimary, colorAccent) {
    c.save();
    if (colorAccent) {
      c.fillStyle = colorAccent;
      c.beginPath();
      c.moveTo(0, waveTopY + 14);
      c.bezierCurveTo(W * 0.26, waveTopY - 26, W * 0.62, waveTopY + 34, W, waveTopY - 8);
      c.lineTo(W, H);
      c.lineTo(0, H);
      c.closePath();
      c.fill();
    }
    c.fillStyle = colorPrimary;
    c.beginPath();
    c.moveTo(0, waveTopY + 6);
    c.bezierCurveTo(W * 0.30, waveTopY + 38, W * 0.66, waveTopY - 24, W, waveTopY + 10);
    c.lineTo(W, H);
    c.lineTo(0, H);
    c.closePath();
    c.fill();
    c.restore();
  }

  function drawSeasonalRibbon(c, W, cy, text, compact = false) {
    const label = String(text || '').trim();
    if (!label) return;
    c.save();
    const fSize = compact ? 22 : 25;
    c.font = `800 ${fSize}px "Montserrat", "Plus Jakarta Sans", sans-serif`;
    const bw = Math.min(W - 110, Math.max(380, c.measureText(label).width + 106));
    const bh = compact ? 48 : 54;
    const bx = (W - bw) / 2;
    const by = cy - bh / 2;

    c.shadowColor = 'rgba(0,0,0,0.34)';
    c.shadowBlur = 16;
    c.shadowOffsetY = 5;
    const g = c.createLinearGradient(bx, by, bx + bw, by);
    g.addColorStop(0, '#b91c1c');
    g.addColorStop(0.5, '#ef4444');
    g.addColorStop(1, '#ea580c');
    c.fillStyle = g;
    roundRectPath(c, bx, by, bw, bh, 999);
    c.fill();
    c.shadowColor = 'transparent';

    c.strokeStyle = '#ffffff';
    c.lineWidth = 3;
    c.stroke();

    // Inner gold hairline & star dots
    c.strokeStyle = 'rgba(253,224,71,0.55)';
    c.lineWidth = 1.2;
    roundRectPath(c, bx + 5, by + 5, bw - 10, bh - 10, 999);
    c.stroke();

    c.fillStyle = '#fde047';
    [bx + 26, bx + bw - 26].forEach((sx) => {
      c.beginPath();
      c.arc(sx, cy, 5, 0, Math.PI * 2);
      c.fill();
    });

    c.fillStyle = '#ffffff';
    c.textAlign = 'center';
    c.textBaseline = 'middle';
    c.fillText(label, W / 2, cy + 1, bw - 74);
    c.restore();
  }

  function drawTopBrandPillBadge(c, x, y) {
    c.save();
    c.shadowColor = 'rgba(0,0,0,0.22)';
    c.shadowBlur = 14;
    c.shadowOffsetY = 4;
    c.fillStyle = 'rgba(255,255,255,0.92)';
    const bw = logoImg ? 186 : 168;
    const bh = 58;
    roundRectPath(c, x, y, bw, bh, 14);
    c.fill();
    c.shadowColor = 'transparent';
    c.strokeStyle = 'rgba(255,255,255,0.95)';
    c.lineWidth = 1.5;
    c.stroke();

    let tx = x + 14;
    if (logoImg) {
      drawLogoContain(c, logoImg, x + 12, y + 9, 40, 40);
      tx = x + 58;
    }
    c.textAlign = 'left';
    c.textBaseline = 'middle';
    c.fillStyle = '#0f172a';
    c.font = '900 18px "Montserrat", "Plus Jakarta Sans", sans-serif';
    c.fillText(shortBrand.toUpperCase(), tx, y + bh / 2 - 7, bw - (tx - x) - 10);
    c.fillStyle = '#475569';
    c.font = '700 11px "Plus Jakarta Sans", sans-serif';
    c.fillText('OFFICIAL TRIP', tx, y + bh / 2 + 10, bw - (tx - x) - 10);
    c.restore();
  }

  function splitMeetingPoints(rawStr) {
    const parts = String(rawStr || '').split(/\s*\|\s*/).map((s) => s.trim()).filter(Boolean);
    if (parts.length >= 2) return parts.slice(0, 2);
    if (parts.length === 1) return [parts[0], 'Booking Fleksibel via WhatsApp'];
    return ['Start Pelabuhan / Pool Utama', 'Info Titik Kumpul via Admin'];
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
    const accentHex = tw.accentColor || '#fde68a';
    const accentRgb = hexToRgb(accentHex);
    const pillHex = tw.pillColor || cfg.brand_color || '#9E3F3B';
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

    // Top scrim gradient
    const topGrad = ctx.createLinearGradient(0, 0, 0, 860);
    topGrad.addColorStop(0, th.c0);
    topGrad.addColorStop(0.55, th.c1);
    topGrad.addColorStop(1, th.c2);
    ctx.fillStyle = topGrad;
    ctx.fillRect(0, 0, W, 860);

    // Bottom scrim gradient
    if (tw.hasBotScrim || String(tw.botTag || '').trim() !== '') {
      const botGrad = ctx.createLinearGradient(0, H - 380, 0, H);
      botGrad.addColorStop(0, 'rgba(15,23,42,0)');
      botGrad.addColorStop(1, th.bot);
      ctx.fillStyle = botGrad;
      ctx.fillRect(0, H - 380, W, 380);
    }

    // Dekorasi bingkai sesuai frameStyle
    const fStyle = tw.frameStyle || 'clean';
    if (fStyle === 'gold_frame') {
      ctx.save();
      const pad = 34;
      ctx.strokeStyle = `rgba(${accentRgb.r},${accentRgb.g},${accentRgb.b},0.45)`;
      ctx.lineWidth = 2;
      roundRectPath(ctx, pad, pad, W - pad * 2, H - pad * 2, 24);
      ctx.stroke();

      // Corner L-brackets tebal
      const arm = 76;
      const inP = 28;
      ctx.strokeStyle = accentHex;
      ctx.lineWidth = 5;
      ctx.lineCap = 'square';
      const corners = [
        [inP, inP, 1, 1],
        [W - inP, inP, -1, 1],
        [inP, H - inP, 1, -1],
        [W - inP, H - inP, -1, -1],
      ];
      corners.forEach(([cx, cy, dx, dy]) => {
        ctx.beginPath();
        ctx.moveTo(cx + dx * arm, cy);
        ctx.lineTo(cx, cy);
        ctx.lineTo(cx, cy + dy * arm);
        ctx.stroke();
      });
      ctx.restore();
    } else if (fStyle === 'ribbon_badge') {
      ctx.save();
      ctx.fillStyle = pillHex;
      ctx.fillRect(0, 0, W, 16);
      ctx.fillStyle = accentHex;
      ctx.fillRect(0, 16, W, 5);
      ctx.restore();
    } else if (fStyle === 'bold_stripe') {
      ctx.save();
      ctx.fillStyle = pillHex;
      ctx.beginPath();
      ctx.moveTo(0, 0);
      ctx.lineTo(310, 0);
      ctx.lineTo(0, 190);
      ctx.closePath();
      ctx.fill();

      ctx.strokeStyle = accentHex;
      ctx.lineWidth = 5;
      ctx.beginPath();
      ctx.moveTo(328, 0);
      ctx.lineTo(0, 202);
      ctx.stroke();

      ctx.fillStyle = pillHex;
      ctx.beginPath();
      ctx.moveTo(W, H);
      ctx.lineTo(W - 310, H);
      ctx.lineTo(W, H - 190);
      ctx.closePath();
      ctx.fill();
      ctx.restore();
    }

    let y = tw.position === 'center' ? 560 : 215;

    // 1. Watermark logo + handle
    const wmText = String(tw.watermark || '').trim().toLowerCase();
    const useLogo = tw.logoMode !== 'hide' && (tw.logoMode === 'white' ? logoWhiteCanvas : logoImg);
    if (wmText !== '' || useLogo) {
      ctx.save();
      ctx.font = '700 22px "Plus Jakarta Sans", "Segoe UI", sans-serif';
      const txtW = wmText ? measureSpacedText(ctx, wmText, 5) : 0;
      const logoSize = useLogo ? 36 : 0;
      const gap = useLogo && wmText ? 12 : 0;
      const totalW = logoSize + gap + txtW;
      const startX = (W - totalW) / 2;

      ctx.shadowColor = 'rgba(0,0,0,0.45)';
      ctx.shadowBlur = 10;
      ctx.shadowOffsetY = 2;
      ctx.globalAlpha = 0.96;

      if (useLogo) {
        drawLogoContain(ctx, useLogo, startX, y, 36, 36);
      }
      if (wmText) {
        ctx.fillStyle = '#ffffff';
        ctx.textBaseline = 'middle';
        let cx = startX + logoSize + gap;
        ctx.textAlign = 'left';
        for (const ch of [...wmText]) {
          ctx.fillText(ch, cx, y + 18);
          cx += ctx.measureText(ch).width + 5;
        }
      }
      ctx.restore();
      y += 50;
    }

    // 2. Script / Eyebrow
    const scriptStr = String(tw.scriptTop || '').trim();
    if (scriptStr !== '') {
      ctx.save();
      ctx.font = '74px "Great Vibes", "Cormorant Garamond", cursive';
      ctx.fillStyle = accentHex;
      ctx.textAlign = 'center';
      ctx.textBaseline = 'top';
      ctx.shadowColor = 'rgba(0,0,0,0.48)';
      ctx.shadowBlur = 18;
      ctx.shadowOffsetY = 4;
      ctx.fillText(scriptStr, W / 2, y);
      ctx.restore();
      y += 78;
    }

    // 3. Headline
    const lines = String(tw.headline || '').split(/\r?\n/).map((s) => s.trim().toUpperCase()).filter(Boolean);
    if (lines.length) {
      const scale = Math.max(85, Math.min(115, Number(tw.textScale || 100))) / 100;
      const isSans = tw.headlineFont === 'sans';
      const baseFSize = lines.length > 1 ? (isSans ? 92 : 100) : (isSans ? 112 : 122);
      const fSize = Math.round(baseFSize * scale);
      const lineH = Math.round(fSize * 1.01);
      ctx.save();
      ctx.font = isSans
        ? `900 ${fSize}px "Montserrat", "Plus Jakarta Sans", sans-serif`
        : `800 ${fSize}px "Playfair Display", Georgia, serif`;
      ctx.fillStyle = '#ffffff';
      ctx.textAlign = 'center';
      ctx.textBaseline = 'top';
      ctx.shadowColor = 'rgba(0,0,0,0.52)';
      ctx.shadowBlur = 26;
      ctx.shadowOffsetY = 6;
      lines.forEach((ln, idx) => {
        ctx.fillText(ln, W / 2, y + idx * lineH, W - 120);
      });
      ctx.restore();
      y += lines.length * lineH + 16;
    }

    // 4. Meta Row OR Pill Badge
    const metaStr = String(tw.metaText || '').trim().toUpperCase();
    if (tw.subMode === 'pill') {
      if (metaStr !== '') {
        ctx.save();
        ctx.font = '800 28px "Plus Jakarta Sans", "Segoe UI", sans-serif';
        const twWidth = measureSpacedText(ctx, metaStr, 1.5);
        const pillW = Math.min(W - 96, twWidth + 68);
        const pillH = 62;
        const px = (W - pillW) / 2;

        ctx.shadowColor = 'rgba(0,0,0,0.34)';
        ctx.shadowBlur = 24;
        ctx.shadowOffsetY = 8;
        ctx.fillStyle = pillHex;
        roundRectPath(ctx, px, y, pillW, pillH, 999);
        ctx.fill();

        ctx.shadowColor = 'transparent';
        ctx.lineWidth = 2.5;
        ctx.strokeStyle = fStyle === 'gold_frame' ? accentHex : '#ffffff';
        ctx.stroke();

        ctx.fillStyle = '#ffffff';
        ctx.textBaseline = 'middle';
        drawSpacedText(ctx, metaStr, W / 2, y + pillH / 2 + 1, 1.5);
        ctx.restore();
        y += pillH + 20;
      }
    } else {
      if (metaStr !== '') {
        ctx.save();
        ctx.font = '700 27px "Plus Jakarta Sans", "Segoe UI", sans-serif';
        const mw = measureSpacedText(ctx, metaStr, 3.5);
        const lineW = 100;
        const midY = y + 18;
        ctx.fillStyle = '#f8fafc';
        ctx.shadowColor = 'rgba(0,0,0,0.45)';
        ctx.shadowBlur = 10;
        ctx.shadowOffsetY = 2;
        ctx.textBaseline = 'middle';
        drawSpacedText(ctx, metaStr, W / 2, midY, 3.5);

        ctx.shadowColor = 'transparent';
        ctx.fillStyle = `rgba(${accentRgb.r},${accentRgb.g},${accentRgb.b},0.72)`;
        const leftEnd = W / 2 - mw / 2 - 20;
        const rightStart = W / 2 + mw / 2 + 20;
        if (leftEnd - lineW > 40) ctx.fillRect(leftEnd - lineW, midY - 1, lineW, 2);
        if (rightStart + lineW < W - 40) ctx.fillRect(rightStart, midY - 1, lineW, 2);
        ctx.restore();
        y += 46;
      }

      const sText = String(tw.strikePrice || '').trim();
      const pText = String(tw.priceText || '').trim();
      const pUnit = String(tw.priceUnit || '').trim();
      if (sText !== '' || pText !== '' || pUnit !== '') {
        ctx.save();
        const isSans = tw.headlineFont === 'sans';
        ctx.font = '700 30px "Plus Jakarta Sans", sans-serif';
        const w0 = sText ? ctx.measureText(sText).width + 22 : 0;
        ctx.font = isSans
          ? '900 58px "Montserrat", "Plus Jakarta Sans", sans-serif'
          : '700 66px "Cormorant Garamond", Georgia, serif';
        const w1 = pText ? ctx.measureText(pText + ' ').width : 0;
        ctx.font = isSans
          ? '700 32px "Plus Jakarta Sans", sans-serif'
          : 'italic 700 38px "Cormorant Garamond", Georgia, serif';
        const w2 = pUnit ? ctx.measureText(pUnit).width : 0;
        const tot = w0 + w1 + w2;
        let px = (W - tot) / 2;

        ctx.textBaseline = 'alphabetic';
        ctx.textAlign = 'left';
        ctx.shadowColor = 'rgba(0,0,0,0.55)';
        ctx.shadowBlur = 18;
        ctx.shadowOffsetY = 4;
        const baseLine = y + 54;

        if (sText) {
          ctx.font = '700 30px "Plus Jakarta Sans", sans-serif';
          const sw = ctx.measureText(sText).width;
          ctx.fillStyle = 'rgba(241,245,249,0.78)';
          ctx.fillText(sText, px, baseLine - 6);
          ctx.shadowColor = 'transparent';
          ctx.strokeStyle = '#ef4444';
          ctx.lineWidth = 4;
          ctx.beginPath();
          ctx.moveTo(px - 4, baseLine - 15);
          ctx.lineTo(px + sw + 4, baseLine - 17);
          ctx.stroke();
          px += sw + 22;
          ctx.shadowColor = 'rgba(0,0,0,0.55)';
        }

        if (pText) {
          ctx.font = isSans
            ? '900 58px "Montserrat", "Plus Jakarta Sans", sans-serif'
            : '700 66px "Cormorant Garamond", Georgia, serif';
          ctx.fillStyle = accentHex;
          ctx.fillText(pText + ' ', px, baseLine);
          px += w1;
        }
        if (pUnit) {
          ctx.font = isSans
            ? '700 32px "Plus Jakarta Sans", sans-serif'
            : 'italic 700 38px "Cormorant Garamond", Georgia, serif';
          ctx.fillStyle = '#ffffff';
          ctx.fillText(pUnit, px, baseLine - 4);
        }
        ctx.restore();
        y += 84;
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
      ctx.shadowColor = 'rgba(0,0,0,0.65)';
      ctx.shadowBlur = 12;
      ctx.shadowOffsetY = 2;
      ctx.fillText(capStr, W / 2, y, W - 110);
      ctx.restore();
    }

    // 6. Optional Bottom CTA / WA Tag (Safe margin di dalam kotak Safe-Zone Reels)
    const botStr = String(tw.botTag || '').trim().toUpperCase();
    if (botStr !== '') {
      ctx.save();
      if (fStyle === 'ribbon_badge' || fStyle === 'gold_frame') {
        ctx.font = '800 22px "Plus Jakarta Sans", "Segoe UI", sans-serif';
        const bw = Math.min(W - 120, measureSpacedText(ctx, botStr, 2.2) + 64);
        const bh = 58;
        const bx = (W - bw) / 2;
        const by = H - 392;
        ctx.fillStyle = fStyle === 'ribbon_badge' ? pillHex : 'rgba(10,16,28,0.82)';
        roundRectPath(ctx, bx, by, bw, bh, 999);
        ctx.fill();
        ctx.strokeStyle = accentHex;
        ctx.lineWidth = 2;
        ctx.stroke();
        ctx.fillStyle = '#ffffff';
        ctx.textBaseline = 'middle';
        drawSpacedText(ctx, botStr, W / 2, by + bh / 2 + 1, 2.2);
      } else {
        ctx.font = '700 22px "Plus Jakarta Sans", "Segoe UI", sans-serif';
        ctx.fillStyle = 'rgba(255,255,255,0.95)';
        ctx.textBaseline = 'middle';
        ctx.shadowColor = 'rgba(0,0,0,0.65)';
        ctx.shadowBlur = 12;
        ctx.shadowOffsetY = 2;
        drawSpacedText(ctx, botStr, W / 2, H - 352, 3.0);
      }
      ctx.restore();
    }

    // 7. Stempel Promo Sudut & Garis Bantu Safe-Zone (khusus preview)
    drawPromoStamp(W, tw.promoStamp, pillHex, accentHex, 152);
    if (!opts.exporting && tw.showSafeZone) {
      drawSafeZoneOverlay(W, H);
    }
  }

  // =========================================================================
  // RENDERER 2: REKAP & ARMADA SHOWCASE (1080x1350 [4:5] atau 1080x1080 [1:1])
  // =========================================================================
  function getRekapDims() {
    const W = 1080;
    const H = state.rk.ratio === '1:1' ? 1080 : 1350;
    return { W, H, isSq: H === 1080 };
  }

  function renderRekapOpsiA() {
    const { W, H, isSq } = getRekapDims();
    canvas.width = W;
    canvas.height = H;
    const rk = state.rk;
    const brandHex = rk.brandColor || '#9E3F3B';

    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, W, H);

    const footH = isSq ? 96 : 110;
    const footY = H - footH;
    const heroH = isSq ? 500 : 668;
    const gap = 6;
    const gridTotalH = footY - heroH;

    if (rkImgs[0]) {
      drawCoverImage(ctx, rkImgs[0], 0, 0, W, heroH, rk.focusY[0]);
    } else {
      drawPlaceholderSlot(ctx, 0, 0, W, heroH, 'Upload Foto Utama (Hero Armada / Rombongan)', 0, true);
    }

    const sky = ctx.createLinearGradient(0, 0, 0, heroH);
    sky.addColorStop(0, 'rgba(7,34,54,0.84)');
    sky.addColorStop(0.5, 'rgba(9,45,70,0.50)');
    sky.addColorStop(0.85, 'rgba(9,45,70,0.06)');
    sky.addColorStop(1, 'rgba(0,0,0,0)');
    ctx.fillStyle = sky;
    ctx.fillRect(0, 0, W, heroH);

    const padX = 52;
    let cursorY = 38;
    ctx.save();
    if (logoWhiteCanvas) {
      drawLogoContain(ctx, logoWhiteCanvas, padX, cursorY + 4, 28, 28);
    }
    const wmHandle = brandHandle.toLowerCase();
    ctx.font = '700 18px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillStyle = 'rgba(255,255,255,0.92)';
    ctx.textBaseline = 'middle';
    let lx = padX + (logoWhiteCanvas ? 38 : 0);
    ctx.textAlign = 'left';
    for (const ch of [...wmHandle]) {
      ctx.fillText(ch, lx, cursorY + 18);
      lx += ctx.measureText(ch).width + 3;
    }

    const badgeTxt = String(rk.weekBadge || '').trim().toUpperCase();
    if (badgeTxt) {
      ctx.font = '900 19px "Plus Jakarta Sans", "Segoe UI", sans-serif';
      const bw = measureSpacedText(ctx, badgeTxt, 2) + 46;
      const bh = 42;
      const bx = W - padX - bw;
      ctx.fillStyle = '#fde68a';
      roundRectPath(ctx, bx, cursorY - 2, bw, bh, 999);
      ctx.fill();
      ctx.fillStyle = '#681e1b';
      drawSpacedText(ctx, badgeTxt, bx + bw / 2, cursorY + bh / 2 - 1, 2);
    }
    ctx.restore();

    cursorY = isSq ? 82 : 98;
    ctx.save();
    ctx.font = `900 ${isSq ? 132 : 154}px "Playfair Display", Georgia, serif`;
    ctx.fillStyle = '#fde68a';
    ctx.textAlign = 'left';
    ctx.textBaseline = 'top';
    ctx.shadowColor = 'rgba(0,0,0,0.45)';
    ctx.shadowBlur = 26;
    ctx.shadowOffsetY = 8;
    const numStr = String(rk.bigNum || '120+');
    ctx.fillText(numStr, padX, cursorY);
    const numW = ctx.measureText(numStr).width;

    ctx.font = `italic 700 ${isSq ? 50 : 58}px "Cormorant Garamond", Georgia, serif`;
    ctx.fillStyle = '#ffffff';
    ctx.shadowBlur = 16;
    ctx.shadowOffsetY = 4;
    ctx.fillText(String(rk.unitWord || 'Peserta'), padX + numW + 18, cursorY + (isSq ? 60 : 74));

    const tripStr = String(rk.tripSub || '').trim().toUpperCase();
    if (tripStr) {
      ctx.font = `800 ${isSq ? 26 : 30}px "Plus Jakarta Sans", "Segoe UI", sans-serif`;
      ctx.fillStyle = '#ffffff';
      ctx.fillText(tripStr, padX, cursorY + (isSq ? 132 : 154), W - padX * 2);
    }
    ctx.restore();

    const locStr = String(rk.locationTag || '').trim();
    if (locStr) {
      ctx.save();
      ctx.font = '700 16px "Plus Jakarta Sans", "Segoe UI", sans-serif';
      const lw = Math.min(W - 80, measureSpacedText(ctx, locStr, 1.2) + 34);
      const lh = 36;
      const lxPos = W - 24 - lw;
      const lyPos = heroH - 16 - lh;
      ctx.fillStyle = 'rgba(15,23,42,0.68)';
      roundRectPath(ctx, lxPos, lyPos, lw, lh, 999);
      ctx.fill();
      ctx.strokeStyle = 'rgba(255,255,255,0.28)';
      ctx.lineWidth = 1;
      ctx.stroke();
      ctx.fillStyle = '#f8fafc';
      ctx.textBaseline = 'middle';
      ctx.textAlign = 'center';
      ctx.fillText(locStr, lxPos + lw / 2, lyPos + lh / 2, lw - 24);
      ctx.restore();
    }

    const cellW = (W - gap) / 2;
    const cellH = (gridTotalH - gap * 3) / 2;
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

    drawFooterBrandBar(W, footY, footH, brandHex, rk.footerName, rk.footerCta, rk.footerSocial);
  }

  function renderRekapOpsiB() {
    const { W, H, isSq } = getRekapDims();
    canvas.width = W;
    canvas.height = H;
    const rk = state.rk;
    const brandHex = rk.brandColor || '#9E3F3B';
    const rgb = hexToRgb(brandHex);

    ctx.fillStyle = '#FAF7F2';
    ctx.fillRect(0, 0, W, H);

    const padX = 48;
    const innerW = W - padX * 2;
    const topY = isSq ? 30 : 42;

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
      ex += ctx.measureText(ch).width + 2.8;
    }

    const statY = topY + 30;
    ctx.font = `900 ${isSq ? 96 : 120}px "Playfair Display", Georgia, serif`;
    ctx.fillStyle = brandHex;
    ctx.textBaseline = 'top';
    const numStr = String(rk.bigNum || '120+');
    ctx.fillText(numStr, padX, statY);
    const numW = ctx.measureText(numStr).width;

    ctx.font = `italic 700 ${isSq ? 42 : 50}px "Cormorant Garamond", Georgia, serif`;
    ctx.fillStyle = '#1e293b';
    ctx.fillText(String(rk.unitWord || 'Peserta'), padX + numW + 16, statY + (isSq ? 16 : 26));

    ctx.font = '700 20px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillStyle = '#64748b';
    ctx.fillText(String(rk.tripSub || ''), padX + numW + 16, statY + (isSq ? 66 : 84), 520);

    if (logoImg) {
      drawLogoContain(ctx, logoImg, W - padX - 165, topY, 165, 70);
    }
    const pillTxt = String(rk.weekBadge || '').trim().toUpperCase();
    if (pillTxt) {
      ctx.font = '800 15px "Plus Jakarta Sans", "Segoe UI", sans-serif';
      const pw = measureSpacedText(ctx, pillTxt, 2) + 34;
      const ph = 34;
      const px = W - padX - pw;
      const py = topY + (isSq ? 78 : 92);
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

    const divY = isSq ? 174 : 210;
    ctx.fillStyle = `rgba(${rgb.r},${rgb.g},${rgb.b},0.16)`;
    ctx.fillRect(padX, divY, innerW, 2);
    ctx.restore();

    const footH = 80;
    const footY = H - 32 - footH;
    const heroY = divY + 18;
    const availH = footY - 16 - heroY;
    const heroH = Math.round(availH * 0.54);
    const gridY = heroY + heroH + 14;
    const gridH = footY - 16 - gridY;

    if (rkImgs[0]) {
      drawCoverImage(ctx, rkImgs[0], padX, heroY, innerW, heroH, rk.focusY[0], 100, 18);
    } else {
      drawPlaceholderSlot(ctx, padX, heroY, innerW, heroH, 'Upload Foto Utama (Hero)', 18, true);
    }

    const locStr = String(rk.locationTag || '').trim();
    if (locStr) {
      ctx.save();
      ctx.font = '800 16px "Plus Jakarta Sans", "Segoe UI", sans-serif';
      const cw = Math.min(innerW - 44, ctx.measureText(locStr).width + 36);
      const ch = 36;
      const cx = padX + 20;
      const cy = heroY + heroH - 18 - ch;
      ctx.fillStyle = 'rgba(250,247,242,0.95)';
      roundRectPath(ctx, cx, cy, cw, ch, 999);
      ctx.fill();
      ctx.fillStyle = shadeHex(brandHex, -10);
      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      ctx.fillText(locStr, cx + cw / 2, cy + ch / 2 + 1, cw - 24);
      ctx.restore();
    }

    const gap = 14;
    const leftW = Math.round((innerW - gap) * 0.575);
    const rightW = innerW - gap - leftW;
    const rightH = (gridH - gap) / 2;

    if (rkImgs[1]) drawCoverImage(ctx, rkImgs[1], padX, gridY, leftW, gridH, rk.focusY[1], 100, 16);
    else drawPlaceholderSlot(ctx, padX, gridY, leftW, gridH, 'Foto 1', 16, false);

    if (rkImgs[2]) drawCoverImage(ctx, rkImgs[2], padX + leftW + gap, gridY, rightW, rightH, rk.focusY[2], 100, 16);
    else drawPlaceholderSlot(ctx, padX + leftW + gap, gridY, rightW, rightH, 'Foto 2', 16, false);

    if (rkImgs[3]) drawCoverImage(ctx, rkImgs[3], padX + leftW + gap, gridY + rightH + gap, rightW, rightH, rk.focusY[3], 100, 16);
    else drawPlaceholderSlot(ctx, padX + leftW + gap, gridY + rightH + gap, rightW, rightH, 'Foto 3', 16, false);

    ctx.save();
    ctx.fillStyle = brandHex;
    roundRectPath(ctx, padX, footY, innerW, footH, 16);
    ctx.fill();
    ctx.textBaseline = 'middle';
    ctx.textAlign = 'left';
    ctx.fillStyle = '#fef3c7';
    ctx.font = '800 20px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillText(String(rk.footerCta || ''), padX + 28, footY + footH / 2 + 1, innerW * 0.5);

    ctx.textAlign = 'right';
    ctx.fillStyle = '#ffffff';
    ctx.font = '600 16px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillText(String(rk.footerSocial || ''), W - padX - 28, footY + footH / 2 + 1, innerW * 0.44);
    ctx.restore();
  }

  // OPSI C: ARMADA / PO BUS SHOWCASE
  function renderRekapOpsiC() {
    const { W, H, isSq } = getRekapDims();
    canvas.width = W;
    canvas.height = H;
    const rk = state.rk;
    const brandHex = rk.brandColor || '#065f46';

    ctx.fillStyle = '#0B1220';
    ctx.fillRect(0, 0, W, H);

    const padX = 44;
    const innerW = W - padX * 2;
    const headH = 88;
    const footH = isSq ? 94 : 108;
    const footY = H - footH;

    // Top Header Bar
    ctx.save();
    if (logoWhiteCanvas) {
      drawLogoContain(ctx, logoWhiteCanvas, padX, 24, 42, 42);
    }
    ctx.textAlign = 'left';
    ctx.textBaseline = 'middle';
    ctx.fillStyle = '#ffffff';
    ctx.font = '800 20px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillText(String(rk.footerName || brandNameFull), padX + (logoWhiteCanvas ? 56 : 0), 36, 560);
    ctx.fillStyle = '#94a3b8';
    ctx.font = '600 15px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillText(String(rk.locationTag || ''), padX + (logoWhiteCanvas ? 56 : 0), 62, 560);

    const badgeTxt = String(rk.weekBadge || 'ARMADA READY').trim().toUpperCase();
    ctx.font = '900 17px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    const bw = measureSpacedText(ctx, badgeTxt, 1.8) + 38;
    const bh = 40;
    ctx.fillStyle = '#fde68a';
    roundRectPath(ctx, W - padX - bw, 24, bw, bh, 999);
    ctx.fill();
    ctx.fillStyle = '#0f172a';
    drawSpacedText(ctx, badgeTxt, W - padX - bw / 2, 24 + bh / 2, 1.8);
    ctx.restore();

    // Hero Armada Photo
    const heroY = headH + 8;
    const chipRowH = 74;
    const bodyAvail = footY - 18 - heroY - chipRowH - 28;
    const heroH = Math.round(bodyAvail * 0.62);
    const subPhotoY = heroY + heroH + chipRowH + 24;
    const subPhotoH = footY - 18 - subPhotoY;

    if (rkImgs[0]) {
      drawCoverImage(ctx, rkImgs[0], padX, heroY, innerW, heroH, rk.focusY[0], 100, 20);
    } else {
      drawPlaceholderSlot(ctx, padX, heroY, innerW, heroH, 'Upload Foto Eksterior Bus / Unit Travel', 20, true);
    }

    // Bottom Hero Overlay Gradient + Big Seat/Stat + Title
    ctx.save();
    roundRectPath(ctx, padX, heroY, innerW, heroH, 20);
    ctx.clip();
    const hGrad = ctx.createLinearGradient(0, heroY + heroH * 0.35, 0, heroY + heroH);
    hGrad.addColorStop(0, 'rgba(6,12,24,0)');
    hGrad.addColorStop(1, 'rgba(6,12,24,0.92)');
    ctx.fillStyle = hGrad;
    ctx.fillRect(padX, heroY, innerW, heroH);

    const numStr = String(rk.bigNum || '59');
    ctx.textAlign = 'left';
    ctx.textBaseline = 'alphabetic';
    ctx.font = `900 ${isSq ? 82 : 96}px "Montserrat", "Plus Jakarta Sans", sans-serif`;
    ctx.fillStyle = '#fde68a';
    ctx.fillText(numStr, padX + 28, heroY + heroH - 58);
    const nw = ctx.measureText(numStr).width;

    ctx.font = `italic 700 ${isSq ? 38 : 44}px "Cormorant Garamond", Georgia, serif`;
    ctx.fillStyle = '#ffffff';
    ctx.fillText(String(rk.unitWord || 'Seat'), padX + 28 + nw + 14, heroY + heroH - 62);

    ctx.font = '800 24px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillStyle = '#e2e8f0';
    ctx.fillText(String(rk.tripSub || '').toUpperCase(), padX + 28, heroY + heroH - 24, innerW - 56);
    ctx.restore();

    // 4 Spec Chips Row
    const chipY = heroY + heroH + 14;
    const rawSpecs = String(rk.specChips || 'Full AC | Reclining Seat | Karaoke & TV | USB Charger')
      .split('|').map((s) => s.trim()).filter(Boolean).slice(0, 4);
    while (rawSpecs.length < 4) rawSpecs.push('Siap Jalan');
    const cGap = 12;
    const chipW = (innerW - cGap * 3) / 4;

    rawSpecs.forEach((lbl, idx) => {
      const cx = padX + idx * (chipW + cGap);
      ctx.save();
      ctx.fillStyle = '#152238';
      roundRectPath(ctx, cx, chipY, chipW, chipRowH, 14);
      ctx.fill();
      ctx.strokeStyle = 'rgba(253,230,138,0.28)';
      ctx.lineWidth = 1.5;
      ctx.stroke();

      ctx.fillStyle = '#fde68a';
      ctx.beginPath();
      ctx.arc(cx + chipW / 2, chipY + 20, 4.5, 0, Math.PI * 2);
      ctx.fill();

      ctx.fillStyle = '#f8fafc';
      ctx.font = '800 17px "Plus Jakarta Sans", "Segoe UI", sans-serif';
      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      ctx.fillText(lbl.toUpperCase(), cx + chipW / 2, chipY + 48, chipW - 18);
      ctx.restore();
    });

    // 2 Interior / Detail Photos Side by Side
    const pGap = 16;
    const subW = (innerW - pGap) / 2;
    if (rkImgs[1]) drawCoverImage(ctx, rkImgs[1], padX, subPhotoY, subW, subPhotoH, rk.focusY[1], 100, 18);
    else drawPlaceholderSlot(ctx, padX, subPhotoY, subW, subPhotoH, 'Foto Interior / Kabin 1', 18, false);

    if (rkImgs[2]) drawCoverImage(ctx, rkImgs[2], padX + subW + pGap, subPhotoY, subW, subPhotoH, rk.focusY[2], 100, 18);
    else drawPlaceholderSlot(ctx, padX + subW + pGap, subPhotoY, subW, subPhotoH, 'Foto Interior / Bagasi 2', 18, false);

    drawFooterBrandBar(W, footY, footH, brandHex, rk.footerName, rk.footerCta, rk.footerSocial);
  }

  // OPSI D: EXECUTIVE DARK LUXURY
  function renderRekapOpsiD() {
    const { W, H, isSq } = getRekapDims();
    canvas.width = W;
    canvas.height = H;
    const rk = state.rk;
    const brandHex = rk.brandColor || '#0f4c81';

    const bg = ctx.createLinearGradient(0, 0, W, H);
    bg.addColorStop(0, '#090F1D');
    bg.addColorStop(1, '#111C33');
    ctx.fillStyle = bg;
    ctx.fillRect(0, 0, W, H);

    const padX = 48;
    const innerW = W - padX * 2;
    const topY = isSq ? 28 : 38;

    ctx.save();
    ctx.font = '800 16px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillStyle = '#fde68a';
    ctx.textAlign = 'left';
    ctx.textBaseline = 'middle';
    ctx.fillText('●  ' + String(rk.eyebrow || rk.tripSub || '').toUpperCase(), padX, topY + 10, 620);

    const statY = topY + 28;
    ctx.font = `900 ${isSq ? 94 : 114}px "Playfair Display", Georgia, serif`;
    ctx.fillStyle = '#fde68a';
    ctx.textBaseline = 'top';
    const numStr = String(rk.bigNum || '120+');
    ctx.fillText(numStr, padX, statY);
    const nw = ctx.measureText(numStr).width;

    ctx.font = `italic 700 ${isSq ? 40 : 48}px "Cormorant Garamond", Georgia, serif`;
    ctx.fillStyle = '#ffffff';
    ctx.fillText(String(rk.unitWord || 'Peserta'), padX + nw + 16, statY + 18);

    ctx.font = '700 19px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillStyle = '#94a3b8';
    ctx.fillText(String(rk.tripSub || ''), padX + nw + 16, statY + (isSq ? 66 : 78), 500);

    if (logoWhiteCanvas) {
      drawLogoContain(ctx, logoWhiteCanvas, W - padX - 150, topY, 150, 62);
    }
    const badgeTxt = String(rk.weekBadge || '').trim().toUpperCase();
    if (badgeTxt) {
      ctx.font = '800 14px "Plus Jakarta Sans", "Segoe UI", sans-serif';
      const pw = measureSpacedText(ctx, badgeTxt, 1.8) + 32;
      const px = W - padX - pw;
      const py = topY + 74;
      ctx.fillStyle = 'rgba(253,230,138,0.14)';
      roundRectPath(ctx, px, py, pw, 34, 999);
      ctx.fill();
      ctx.strokeStyle = 'rgba(253,230,138,0.5)';
      ctx.lineWidth = 1;
      ctx.stroke();
      ctx.fillStyle = '#fde68a';
      ctx.textBaseline = 'middle';
      drawSpacedText(ctx, badgeTxt, px + pw / 2, py + 17, 1.8);
    }

    const divY = isSq ? 168 : 198;
    ctx.fillStyle = 'rgba(253,230,138,0.22)';
    ctx.fillRect(padX, divY, innerW, 1.5);
    ctx.restore();

    const footH = isSq ? 92 : 104;
    const footY = H - footH;
    const heroY = divY + 18;
    const availH = footY - 20 - heroY;
    const heroH = Math.round(availH * 0.62);
    const gap = 14;
    const gridY = heroY + heroH + gap;
    const gridH = footY - 20 - gridY;

    if (rkImgs[0]) drawCoverImage(ctx, rkImgs[0], padX, heroY, innerW, heroH, rk.focusY[0], 100, 18);
    else drawPlaceholderSlot(ctx, padX, heroY, innerW, heroH, 'Upload Foto Utama (Hero)', 18, true);

    const locStr = String(rk.locationTag || '').trim();
    if (locStr) {
      ctx.save();
      ctx.font = '700 16px "Plus Jakarta Sans", "Segoe UI", sans-serif';
      const cw = Math.min(innerW - 40, ctx.measureText(locStr).width + 36);
      ctx.fillStyle = 'rgba(9,15,29,0.84)';
      roundRectPath(ctx, padX + 18, heroY + heroH - 52, cw, 34, 999);
      ctx.fill();
      ctx.strokeStyle = 'rgba(253,230,138,0.45)';
      ctx.lineWidth = 1;
      ctx.stroke();
      ctx.fillStyle = '#fde68a';
      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      ctx.fillText(locStr, padX + 18 + cw / 2, heroY + heroH - 35, cw - 20);
      ctx.restore();
    }

    // 3 Equal Columns Grid
    const colW = (innerW - gap * 2) / 3;
    for (let i = 0; i < 3; i++) {
      const gx = padX + i * (colW + gap);
      const slot = i + 1;
      if (rkImgs[slot]) drawCoverImage(ctx, rkImgs[slot], gx, gridY, colW, gridH, rk.focusY[slot], 100, 14);
      else drawPlaceholderSlot(ctx, gx, gridY, colW, gridH, `Foto ${slot}`, 14, false);
    }

    drawFooterBrandBar(W, footY, footH, brandHex, rk.footerName, rk.footerCta, rk.footerSocial);
  }

  // OPSI E: TESTIMONI & HIGHLIGHT PELANGGAN
  function renderRekapOpsiE() {
    const { W, H, isSq } = getRekapDims();
    canvas.width = W;
    canvas.height = H;
    const rk = state.rk;
    const brandHex = rk.brandColor || '#9E3F3B';
    const rgb = hexToRgb(brandHex);

    ctx.fillStyle = '#FAF7F2';
    ctx.fillRect(0, 0, W, H);

    const footH = isSq ? 92 : 106;
    const footY = H - footH;
    const heroH = Math.round((H - footH) * 0.58);

    if (rkImgs[0]) {
      drawCoverImage(ctx, rkImgs[0], 0, 0, W, heroH, rk.focusY[0]);
    } else {
      drawPlaceholderSlot(ctx, 0, 0, W, heroH, 'Upload Foto Rombongan / Penumpang Bahagia', 0, true);
    }

    const sky = ctx.createLinearGradient(0, 0, 0, heroH);
    sky.addColorStop(0, 'rgba(10,20,34,0.72)');
    sky.addColorStop(0.5, 'rgba(10,20,34,0.18)');
    sky.addColorStop(1, 'rgba(10,20,34,0.68)');
    ctx.fillStyle = sky;
    ctx.fillRect(0, 0, W, heroH);

    // Top bar
    const padX = 48;
    ctx.save();
    if (logoWhiteCanvas) drawLogoContain(ctx, logoWhiteCanvas, padX, 32, 34, 34);
    ctx.font = '700 18px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillStyle = '#ffffff';
    ctx.textAlign = 'left';
    ctx.textBaseline = 'middle';
    ctx.fillText('@' + brandHandle.toLowerCase(), padX + (logoWhiteCanvas ? 44 : 0), 49);

    const bTxt = String(rk.weekBadge || 'TESTIMONI').toUpperCase();
    ctx.font = '900 17px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    const bw = measureSpacedText(ctx, bTxt, 1.8) + 38;
    ctx.fillStyle = '#fde68a';
    roundRectPath(ctx, W - padX - bw, 28, bw, 40, 999);
    ctx.fill();
    ctx.fillStyle = '#0f172a';
    drawSpacedText(ctx, bTxt, W - padX - bw / 2, 48, 1.8);
    ctx.restore();

    // Overlapping Quote Card
    const cardX = 48;
    const cardY = heroH - 72;
    const cardW = W - cardX * 2;
    const cardH = footY - 26 - cardY;

    ctx.save();
    ctx.shadowColor = 'rgba(15,23,42,0.14)';
    ctx.shadowBlur = 32;
    ctx.shadowOffsetY = 12;
    ctx.fillStyle = '#ffffff';
    roundRectPath(ctx, cardX, cardY, cardW, cardH, 24);
    ctx.fill();
    ctx.shadowColor = 'transparent';
    ctx.strokeStyle = `rgba(${rgb.r},${rgb.g},${rgb.b},0.18)`;
    ctx.lineWidth = 1.5;
    ctx.stroke();

    // Stars + Stat Badge
    ctx.font = '800 34px "Segoe UI", sans-serif';
    ctx.fillStyle = '#f59e0b';
    ctx.textAlign = 'left';
    ctx.textBaseline = 'middle';
    ctx.fillText('★★★★★', cardX + 38, cardY + 50);

    const statLabel = `${rk.bigNum || '5.0'} ${rk.unitWord || 'Rating'}`;
    ctx.font = '800 18px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    const sbW = ctx.measureText(statLabel).width + 36;
    ctx.fillStyle = `rgba(${rgb.r},${rgb.g},${rgb.b},0.10)`;
    roundRectPath(ctx, cardX + cardW - 38 - sbW, cardY + 30, sbW, 40, 999);
    ctx.fill();
    ctx.fillStyle = brandHex;
    ctx.textAlign = 'center';
    ctx.fillText(statLabel, cardX + cardW - 38 - sbW / 2, cardY + 50);

    // Quote Body
    ctx.textAlign = 'left';
    ctx.textBaseline = 'top';
    ctx.fillStyle = '#0f172a';
    ctx.font = `italic 700 ${isSq ? 29 : 34}px "Cormorant Garamond", Georgia, serif`;
    const quoteLines = wrapTextLines(ctx, rk.quote || REKAP_PRESETS.testimoni.quote, cardW - 76, 4);
    const lineH = isSq ? 38 : 46;
    let qy = cardY + 92;
    quoteLines.forEach((ln) => {
      ctx.fillText(ln, cardX + 38, qy, cardW - 76);
      qy += lineH;
    });

    // Author + Trip Info bottom of card
    ctx.fillStyle = `rgba(${rgb.r},${rgb.g},${rgb.b},0.14)`;
    ctx.fillRect(cardX + 38, cardY + cardH - 84, cardW - 76, 1.5);

    ctx.fillStyle = brandHex;
    ctx.font = '800 20px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillText(String(rk.quoteAuthor || REKAP_PRESETS.testimoni.quoteAuthor), cardX + 38, cardY + cardH - 66, cardW - 76);

    ctx.fillStyle = '#64748b';
    ctx.font = '600 16px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillText(`${rk.tripSub || ''} • ${rk.locationTag || ''}`, cardX + 38, cardY + cardH - 36, cardW - 76);
    ctx.restore();

    drawFooterBrandBar(W, footY, footH, brandHex, rk.footerName, rk.footerCta, rk.footerSocial);
  }

  // =========================================================================
  // RENDERER 3: POSTER TARIF / JADWAL / ARMADA (4:5 | 1:1 | 9:16)
  // =========================================================================
  function getScheduleDims() {
    const W = 1080;
    const ratio = state.sc.ratio || '4:5';
    const H = ratio === '1:1' ? 1080 : (ratio === '9:16' ? 1920 : 1350);
    return { W, H, ratio };
  }

  function renderScheduleTropicalGlass(W, H, ratio, opts = {}) {
    const sc = state.sc;
    const isSq = ratio === '1:1';
    const isStory = ratio === '9:16';
    const brandHex = sc.brandColor || '#059669';

    // 1. Bright full-bleed background
    if (scBgImg) {
      drawCoverImage(ctx, scBgImg, 0, 0, W, H, sc.focusY);
    } else {
      const sky = ctx.createLinearGradient(0, 0, W, H);
      sky.addColorStop(0, '#0284c7');
      sky.addColorStop(0.38, '#06b6d4');
      sky.addColorStop(0.72, '#0d9488');
      sky.addColorStop(1, '#064e3b');
      ctx.fillStyle = sky;
      ctx.fillRect(0, 0, W, H);
      // Warm sunlit glow top-right
      const sun = ctx.createRadialGradient(W * 0.82, H * 0.14, 20, W * 0.82, H * 0.14, W * 0.55);
      sun.addColorStop(0, 'rgba(254, 240, 138, 0.42)');
      sun.addColorStop(1, 'rgba(254, 240, 138, 0)');
      ctx.fillStyle = sun;
      ctx.fillRect(0, 0, W, H);
    }

    // Readability vignettes (airy bright mid-section, clear top & footer)
    const topV = ctx.createLinearGradient(0, 0, 0, H * 0.34);
    topV.addColorStop(0, 'rgba(6, 32, 52, 0.46)');
    topV.addColorStop(1, 'rgba(6, 32, 52, 0)');
    ctx.fillStyle = topV;
    ctx.fillRect(0, 0, W, H * 0.34);

    const botV = ctx.createLinearGradient(0, H * 0.64, 0, H);
    botV.addColorStop(0, 'rgba(5, 24, 42, 0)');
    botV.addColorStop(0.55, 'rgba(5, 24, 42, 0.52)');
    botV.addColorStop(1, 'rgba(4, 18, 34, 0.84)');
    ctx.fillStyle = botV;
    ctx.fillRect(0, H * 0.64, W, H * 0.36);

    // 2. Top Brand Pill + OPENTRIP Brush + Duration
    const topPad = isSq ? 32 : (isStory ? 56 : 42);
    drawTopBrandPillBadge(ctx, 42, topPad);

    const badgeTxt = String(sc.badge || 'OPENTRIP').trim().toUpperCase();
    const durTxt = String(sc.duration || '2D1N').trim().toUpperCase();
    ctx.save();
    const bCenterY = topPad + 30;
    ctx.font = '900 22px "Montserrat", "Plus Jakarta Sans", sans-serif';
    const bw = Math.min(270, Math.max(150, ctx.measureText(badgeTxt).width + 44));
    drawBrushRibbon(ctx, 440, bCenterY, bw, 46, '#ef4444', -0.05);
    ctx.fillStyle = '#ffffff';
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.fillText(badgeTxt, 440, bCenterY + 1, bw - 24);

    if (durTxt) {
      ctx.textAlign = 'left';
      ctx.font = '900 40px "Fredoka", "Montserrat", sans-serif';
      drawOutlinedText(ctx, durTxt, 440 + bw / 2 + 24, bCenterY + 2, W - (440 + bw / 2 + 64), '#ffffff', '#0f172a', 8);
    }
    ctx.restore();

    // 3. Giant Outlined Headline + Brush Script Subtitle
    const heroY = isSq ? 148 : (isStory ? 240 : 188);
    const titleTxt = String(sc.title || 'PULAU PARI').trim().toUpperCase();
    const titleSize = isSq ? 82 : (isStory ? 104 : 96);
    ctx.save();
    ctx.textAlign = 'center';
    ctx.textBaseline = 'top';
    ctx.font = `700 ${titleSize}px "Fredoka", "Montserrat", sans-serif`;
    drawOutlinedText(ctx, titleTxt, W / 2, heroY, W - 92, '#ffffff', '#0c3547', 16, 'rgba(0,0,0,0.34)');

    const scriptTxt = String(sc.scriptTop || 'Kepulauan Seribu').trim();
    const brushY = heroY + titleSize + 24;
    if (scriptTxt) {
      ctx.font = `${isSq ? 46 : 56}px "Pacifico", "Great Vibes", cursive`;
      const sw = Math.min(W - 140, Math.max(400, ctx.measureText(scriptTxt).width + 130));
      drawBrushRibbon(ctx, W / 2, brushY + 22, sw, isSq ? 66 : 78, brandHex, -0.025);
      ctx.shadowColor = 'rgba(0,0,0,0.28)';
      ctx.shadowBlur = 10;
      ctx.shadowOffsetY = 3;
      ctx.fillStyle = '#ffffff';
      ctx.textBaseline = 'middle';
      ctx.fillText(scriptTxt, W / 2, brushY + 18, sw - 54);
    }
    ctx.restore();

    // Optional Seasonal Banner right below Hero
    const hasSeasonal = String(sc.seasonalBanner || '').trim() !== '';
    if (hasSeasonal) {
      drawSeasonalRibbon(ctx, W, brushY + (isSq ? 88 : 106), sc.seasonalBanner, isSq);
    }

    // 4. Right-Side 2 Stacked Frosted Glassmorphism Price Cards
    const footH = isSq ? 156 : (isStory ? 236 : 186);
    const footTop = H - footH;
    const cardsAreaTop = brushY + (hasSeasonal ? (isSq ? 132 : 158) : (isSq ? 82 : 108));
    const cardsAreaBot = footTop - (isSq ? 24 : 36);
    const availCardsH = Math.max(250, cardsAreaBot - cardsAreaTop);
    const cardGap = isSq ? 16 : 22;
    const gCardH = Math.min(isStory ? 210 : 182, Math.floor((availCardsH - cardGap) / 2));
    const gCardW = isSq ? 470 : 495;
    const gCardX = W - 44 - gCardW;
    const firstCardY = cardsAreaTop + Math.max(0, Math.round((availCardsH - (gCardH * 2 + cardGap)) * 0.45));

    const optsArr = [
      { title: sc.opt1Title || 'VIA ANGKE', sub: sc.opt1Sub || 'Kapal Fery Tradisional', price: sc.opt1Price || 'Rp 390.000', strike: sc.strikePrice || '' },
      { title: sc.opt2Title || 'VIA SPEEDBOAT', sub: sc.opt2Sub || 'Pelabuhan Marina / Sunda', price: sc.opt2Price || 'Rp 800.000', strike: '' },
    ];

    optsArr.forEach((opt, idx) => {
      const cy = firstCardY + idx * (gCardH + cardGap);
      ctx.save();
      ctx.shadowColor = 'rgba(0,0,0,0.34)';
      ctx.shadowBlur = 24;
      ctx.shadowOffsetY = 10;
      ctx.fillStyle = idx === 0 ? 'rgba(9, 44, 68, 0.58)' : 'rgba(6, 52, 66, 0.62)';
      roundRectPath(ctx, gCardX, cy, gCardW, gCardH, 24);
      ctx.fill();
      ctx.shadowColor = 'transparent';

      ctx.strokeStyle = 'rgba(255,255,255,0.72)';
      ctx.lineWidth = 2.5;
      ctx.stroke();

      // Subtle inner highlight line top
      ctx.strokeStyle = 'rgba(255,255,255,0.22)';
      ctx.lineWidth = 1.2;
      roundRectPath(ctx, gCardX + 6, cy + 6, gCardW - 12, gCardH - 12, 20);
      ctx.stroke();

      // Left accent bar
      ctx.fillStyle = idx === 0 ? '#fde047' : '#38bdf8';
      roundRectPath(ctx, gCardX + 18, cy + 24, 6, gCardH - 48, 3);
      ctx.fill();

      const tx = gCardX + 38;
      const maxTw = gCardW - 58;
      ctx.textAlign = 'left';
      ctx.textBaseline = 'top';
      ctx.fillStyle = '#ffffff';
      ctx.font = `900 ${isSq ? 26 : 30}px "Montserrat", "Plus Jakarta Sans", sans-serif`;
      ctx.fillText(String(opt.title).toUpperCase(), tx, cy + Math.round(gCardH * 0.14), maxTw);

      ctx.fillStyle = '#e2e8f0';
      ctx.font = `italic 600 ${isSq ? 16 : 18}px "Plus Jakarta Sans", sans-serif`;
      ctx.fillText(String(opt.sub || ''), tx, cy + Math.round(gCardH * 0.36), maxTw);

      if (opt.strike) {
        ctx.font = '700 17px "Plus Jakarta Sans", sans-serif';
        const sw = ctx.measureText(opt.strike).width;
        const sy = cy + Math.round(gCardH * 0.52);
        ctx.fillStyle = 'rgba(255,255,255,0.72)';
        ctx.fillText(opt.strike, tx, sy);
        ctx.strokeStyle = '#ef4444';
        ctx.lineWidth = 2.5;
        ctx.beginPath();
        ctx.moveTo(tx - 2, sy + 9);
        ctx.lineTo(tx + sw + 2, sy + 9);
        ctx.stroke();
      }

      ctx.fillStyle = idx === 0 ? '#fde047' : '#ffffff';
      ctx.font = `700 ${isSq ? 38 : 44}px "Fredoka", "Montserrat", sans-serif`;
      ctx.textBaseline = 'bottom';
      ctx.fillText(String(opt.price || ''), tx, cy + gCardH - Math.round(gCardH * 0.13), maxTw);
      ctx.restore();
    });

    // Optional Floating Highlight Chip on Left Side (Story 9:16 or when rows exist)
    const rawItems = String(sc.rowsText || '').split(/\r?\n/).map((s) => s.split('|')[0].trim()).filter(Boolean).slice(0, 4);
    if (rawItems.length && (isStory || !scBgImg)) {
      ctx.save();
      const bx = 44;
      const bw2 = W - gCardW - 116;
      const bh2 = Math.min(gCardH * 2 + cardGap, 66 + rawItems.length * 46);
      const by2 = firstCardY + Math.round((gCardH * 2 + cardGap - bh2) / 2);
      ctx.fillStyle = 'rgba(7, 29, 48, 0.54)';
      roundRectPath(ctx, bx, by2, bw2, bh2, 22);
      ctx.fill();
      ctx.strokeStyle = 'rgba(255,255,255,0.45)';
      ctx.lineWidth = 1.8;
      ctx.stroke();
      ctx.fillStyle = '#fde047';
      ctx.font = '800 17px "Montserrat", sans-serif';
      ctx.textAlign = 'left';
      ctx.textBaseline = 'top';
      ctx.fillText(String(sc.cardHeading || 'INCLUDE PAKET').toUpperCase(), bx + 22, by2 + 20, bw2 - 44);
      rawItems.forEach((it, i) => {
        const iy = by2 + 56 + i * 44;
        drawSocialVectorIcon(ctx, 'check', bx + 32, iy + 11, 11, brandHex, '#ffffff');
        ctx.fillStyle = '#f8fafc';
        ctx.font = '700 18px "Plus Jakarta Sans", sans-serif';
        ctx.fillText(it, bx + 52, iy + 1, bw2 - 70);
      });
      ctx.restore();
    }

    // 5. Bottom Footer: Left BOOK NOW + WA/IG/TikTok | Right Checkmarked Meeting Points
    const safeBotOffset = isStory ? 44 : 0;
    const fBaseY = footTop - (isStory ? 18 : 0);
    ctx.save();
    const ctaTxt = String(sc.footerCta || 'BOOK NOW').trim().toUpperCase();
    ctx.font = '900 20px "Montserrat", "Plus Jakarta Sans", sans-serif';
    const ctaW = Math.min(260, Math.max(175, ctx.measureText(ctaTxt).width + 44));
    ctx.fillStyle = '#f97316';
    roundRectPath(ctx, 44, fBaseY, ctaW, 42, 999);
    ctx.fill();
    ctx.fillStyle = '#ffffff';
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.fillText(ctaTxt, 44 + ctaW / 2, fBaseY + 21, ctaW - 20);

    const contacts = [
      { kind: 'wa', text: waNum, col: '#22c55e' },
      { kind: 'ig', text: sc.socialIg || ('@' + brandHandle), col: '#ec4899' },
      { kind: 'tiktok', text: sc.socialTiktok || ('@' + brandHandle), col: '#0f172a' },
    ];
    contacts.forEach((ct, idx) => {
      const ry = fBaseY + 58 + idx * 34;
      drawSocialVectorIcon(ctx, ct.kind, 58, ry, 13, ct.col, '#ffffff');
      ctx.fillStyle = '#ffffff';
      ctx.textAlign = 'left';
      ctx.textBaseline = 'middle';
      ctx.font = '700 18px "Plus Jakarta Sans", sans-serif';
      ctx.fillText(ct.text, 82, ry + 1, 370);
    });

    const mPts = splitMeetingPoints(sc.meetingPoint);
    mPts.forEach((pt, idx) => {
      const py = fBaseY + 62 + idx * 46;
      const px = 490;
      drawSocialVectorIcon(ctx, 'check', px, py, 14, '#22c55e', '#ffffff');
      ctx.fillStyle = '#ffffff';
      ctx.textAlign = 'left';
      ctx.textBaseline = 'middle';
      ctx.font = '800 19px "Plus Jakarta Sans", sans-serif';
      ctx.fillText(pt, px + 26, py + 1, W - px - 68);
    });
    ctx.restore();

    if (isStory) {
      drawWaveBand(ctx, W, H, H - safeBotOffset, brandHex, '#38bdf8');
    }

    drawPromoStamp(W, sc.promoStamp, brandHex, '#fde68a', firstCardY - 40);
    if (!opts.exporting && sc.showSafeZone && ratio === '9:16') {
      drawSafeZoneOverlay(W, H);
    }
  }

  function renderScheduleTropicalSplit(W, H, ratio, opts = {}) {
    const sc = state.sc;
    const isSq = ratio === '1:1';
    const isStory = ratio === '9:16';
    const brandHex = sc.brandColor || '#db2777';
    const footerSplitY = isSq ? Math.round(H * 0.67) : (isStory ? Math.round(H * 0.66) : Math.round(H * 0.68));

    // 1. Top Bright Photo + White Sand Footer Base
    if (scBgImg) {
      drawCoverImage(ctx, scBgImg, 0, 0, W, footerSplitY + 80, sc.focusY);
    } else {
      const sky = ctx.createLinearGradient(0, 0, W, footerSplitY + 80);
      sky.addColorStop(0, '#0ea5e9');
      sky.addColorStop(0.55, '#38bdf8');
      sky.addColorStop(1, '#14b8a6');
      ctx.fillStyle = sky;
      ctx.fillRect(0, 0, W, footerSplitY + 80);
    }

    // Subtle top scrim for pill/headline readability
    const topV = ctx.createLinearGradient(0, 0, 0, footerSplitY * 0.55);
    topV.addColorStop(0, 'rgba(6, 36, 62, 0.36)');
    topV.addColorStop(1, 'rgba(6, 36, 62, 0)');
    ctx.fillStyle = topV;
    ctx.fillRect(0, 0, W, footerSplitY * 0.55);

    // Smooth white beach blend into clean lower footer
    const sandBlend = ctx.createLinearGradient(0, footerSplitY - 70, 0, footerSplitY + 35);
    sandBlend.addColorStop(0, 'rgba(255,255,255,0)');
    sandBlend.addColorStop(1, '#ffffff');
    ctx.fillStyle = sandBlend;
    ctx.fillRect(0, footerSplitY - 70, W, 106);

    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, footerSplitY + 34, W, H - (footerSplitY + 34));

    // 2. Top Brand Pill + Top White Duration Pill
    const topY = isSq ? 28 : (isStory ? 54 : 38);
    drawTopBrandPillBadge(ctx, 40, topY);

    const durTxt = String(sc.duration || '2 HARI 1 MALAM | 2D1N').trim().toUpperCase();
    ctx.save();
    ctx.font = '800 18px "Montserrat", "Plus Jakarta Sans", sans-serif';
    const dw = Math.min(540, Math.max(240, ctx.measureText(durTxt).width + 48));
    const dx = Math.max(245, Math.round((W - dw) / 2) + 60);
    ctx.shadowColor = 'rgba(0,0,0,0.16)';
    ctx.shadowBlur = 12;
    ctx.fillStyle = '#ffffff';
    roundRectPath(ctx, dx, topY + 8, dw, 42, 999);
    ctx.fill();
    ctx.shadowColor = 'transparent';
    ctx.fillStyle = '#0f172a';
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.fillText(durTxt, dx + dw / 2, topY + 29, dw - 28);
    ctx.restore();

    // 3. Giant Outlined Headline + Cursive Script + Yellow Brush Banner
    const headY = isSq ? 122 : (isStory ? 210 : 162);
    const titleTxt = String(sc.title || 'PULAU TIDUNG').trim().toUpperCase();
    const titleSize = isSq ? 78 : (isStory ? 96 : 88);
    ctx.save();
    ctx.textAlign = 'center';
    ctx.textBaseline = 'top';
    ctx.font = `700 ${titleSize}px "Fredoka", "Montserrat", sans-serif`;
    drawOutlinedText(ctx, titleTxt, W / 2, headY, W - 88, '#ffffff', '#0f2942', 14, 'rgba(0,0,0,0.28)');

    const scriptTxt = String(sc.scriptTop || 'Kepulauan Seribu').trim();
    let subBotY = headY + titleSize + 10;
    if (scriptTxt) {
      const sSize = isSq ? 40 : 48;
      ctx.font = `${sSize}px "Pacifico", "Great Vibes", cursive`;
      drawOutlinedText(ctx, scriptTxt, W / 2, subBotY, W - 120, '#ffffff', '#0f2942', 8, 'rgba(0,0,0,0.22)');
      subBotY += sSize + 18;
    }

    const badgeTxt = String(sc.badge || 'OPENTRIP').trim().toUpperCase();
    ctx.font = '900 28px "Montserrat", "Plus Jakarta Sans", sans-serif';
    const bbw = Math.min(440, Math.max(250, ctx.measureText(badgeTxt).width + 76));
    const brushCY = subBotY + 34;
    drawBrushRibbon(ctx, W / 2, brushCY, bbw, 56, '#facc15', -0.02);
    ctx.fillStyle = '#0f172a';
    ctx.textBaseline = 'middle';
    ctx.fillText(badgeTxt, W / 2, brushCY + 1, bbw - 40);
    ctx.restore();

    // Optional Seasonal Banner if set
    if (String(sc.seasonalBanner || '').trim()) {
      drawSeasonalRibbon(ctx, W, brushCY + 66, sc.seasonalBanner, true);
    }

    // 4. Dual Side-by-Side Vibrant Gradient Price Cards (with thick white border + drop shadow)
    const pCardH = isSq ? 156 : (isStory ? 210 : 182);
    const pCardY = footerSplitY - Math.round(pCardH * 0.44);
    const cGap = 28;
    const pCardW = Math.round((W - 88 - cGap) / 2);
    const leftX = 44;

    const cards = [
      { title: sc.opt1Title || 'VIA ANGKE', sub: sc.opt1Sub || 'Kapal Fery Tradisional', price: sc.opt1Price || 'Rp 370.000', strike: sc.strikePrice || '' },
      { title: sc.opt2Title || 'VIA SPEEDBOAT', sub: sc.opt2Sub || 'Pelabuhan Marina / Sunda', price: sc.opt2Price || 'Rp 800.000', strike: '' },
    ];

    cards.forEach((cd, i) => {
      const cx = leftX + i * (pCardW + cGap);
      ctx.save();
      ctx.shadowColor = 'rgba(15,23,42,0.28)';
      ctx.shadowBlur = 24;
      ctx.shadowOffsetY = 10;
      const g = ctx.createLinearGradient(cx, pCardY, cx + pCardW, pCardY + pCardH);
      if (i === 0) {
        g.addColorStop(0, shadeHex(brandHex, 8));
        g.addColorStop(1, shadeHex(brandHex, -12));
      } else {
        g.addColorStop(0, shadeHex(brandHex, -8));
        g.addColorStop(1, '#0284c7');
      }
      ctx.fillStyle = g;
      roundRectPath(ctx, cx, pCardY, pCardW, pCardH, 22);
      ctx.fill();
      ctx.shadowColor = 'transparent';

      ctx.strokeStyle = '#ffffff';
      ctx.lineWidth = 5;
      ctx.stroke();

      const midX = cx + pCardW / 2;
      ctx.textAlign = 'center';
      ctx.textBaseline = 'top';
      ctx.fillStyle = '#ffffff';
      ctx.font = `900 ${isSq ? 24 : 28}px "Montserrat", "Plus Jakarta Sans", sans-serif`;
      ctx.fillText(String(cd.title).toUpperCase(), midX, pCardY + Math.round(pCardH * 0.12), pCardW - 34);

      ctx.fillStyle = 'rgba(255,255,255,0.9)';
      ctx.font = `600 ${isSq ? 15 : 17}px "Plus Jakarta Sans", sans-serif`;
      ctx.fillText(String(cd.sub || ''), midX, pCardY + Math.round(pCardH * 0.34), pCardW - 34);

      ctx.fillStyle = 'rgba(255,255,255,0.34)';
      ctx.fillRect(cx + 36, pCardY + Math.round(pCardH * 0.52), pCardW - 72, 2);

      if (cd.strike) {
        ctx.font = '700 16px "Plus Jakarta Sans", sans-serif';
        const sw = ctx.measureText(cd.strike).width;
        const sy = pCardY + Math.round(pCardH * 0.54);
        ctx.fillStyle = '#fde68a';
        ctx.fillText(cd.strike, midX, sy);
        ctx.strokeStyle = '#ffffff';
        ctx.lineWidth = 2;
        ctx.beginPath();
        ctx.moveTo(midX - sw / 2 - 4, sy + 8);
        ctx.lineTo(midX + sw / 2 + 4, sy + 8);
        ctx.stroke();
      }

      ctx.fillStyle = '#ffffff';
      ctx.font = `700 ${isSq ? 38 : 44}px "Fredoka", "Montserrat", sans-serif`;
      ctx.textBaseline = 'bottom';
      ctx.fillText(String(cd.price || ''), midX, pCardY + pCardH - Math.round(pCardH * 0.10), pCardW - 30);
      ctx.restore();
    });

    // Optional Key Highlights Row in 9:16 Story above Footer
    const footContentTop = pCardY + pCardH + (isSq ? 18 : 26);
    if (isStory) {
      const items = String(sc.rowsText || '').split(/\r?\n/).map((s) => s.split('|')[0].trim()).filter(Boolean).slice(0, 4);
      if (items.length) {
        ctx.save();
        const boxY = footContentTop;
        const boxH = 195;
        ctx.fillStyle = '#f8fafc';
        roundRectPath(ctx, 44, boxY, W - 88, boxH, 18);
        ctx.fill();
        ctx.strokeStyle = '#e2e8f0';
        ctx.lineWidth = 1.5;
        ctx.stroke();
        ctx.fillStyle = brandHex;
        ctx.font = '800 18px "Montserrat", sans-serif';
        ctx.textAlign = 'left';
        ctx.textBaseline = 'top';
        ctx.fillText(String(sc.cardHeading || 'FASILITAS & DESTINASI').toUpperCase(), 68, boxY + 18);
        const colW = (W - 140) / 2;
        items.forEach((it, idx) => {
          const ix = 68 + (idx % 2) * colW;
          const iy = boxY + 58 + Math.floor(idx / 2) * 56;
          drawSocialVectorIcon(ctx, 'check', ix + 12, iy + 14, 12, brandHex, '#ffffff');
          ctx.fillStyle = '#0f172a';
          ctx.font = '700 20px "Plus Jakarta Sans", sans-serif';
          ctx.fillText(it, ix + 34, iy + 3, colW - 44);
        });
        ctx.restore();
      }
    }

    // 5. Clean White Footer Columns + Bottom Ocean Wave
    const fRowY = isStory ? (H - 250) : footContentTop;
    ctx.save();
    const ctaTxt = String(sc.footerCta || 'BOOK NOW').trim().toUpperCase();
    ctx.font = '900 20px "Montserrat", "Plus Jakarta Sans", sans-serif';
    const ctaW = Math.min(250, Math.max(175, ctx.measureText(ctaTxt).width + 44));
    ctx.fillStyle = brandHex;
    roundRectPath(ctx, 48, fRowY, ctaW, 42, 999);
    ctx.fill();
    ctx.fillStyle = '#ffffff';
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.fillText(ctaTxt, 48 + ctaW / 2, fRowY + 21, ctaW - 20);

    const contacts = [
      { kind: 'wa', text: waNum, col: '#16a34a' },
      { kind: 'ig', text: sc.socialIg || ('@' + brandHandle), col: '#db2777' },
      { kind: 'tiktok', text: sc.socialTiktok || ('@' + brandHandle), col: '#0f172a' },
    ];
    contacts.forEach((ct, idx) => {
      const ry = fRowY + 56 + idx * 32;
      drawSocialVectorIcon(ctx, ct.kind, 60, ry, 12, ct.col, '#ffffff');
      ctx.fillStyle = '#0f172a';
      ctx.textAlign = 'left';
      ctx.textBaseline = 'middle';
      ctx.font = '700 18px "Plus Jakarta Sans", sans-serif';
      ctx.fillText(ct.text, 82, ry + 1, 360);
    });

    // Vertical divider
    ctx.fillStyle = '#cbd5e1';
    ctx.fillRect(466, fRowY + 6, 2, 134);

    // Right Departure Points
    const mPts = splitMeetingPoints(sc.meetingPoint);
    ctx.fillStyle = brandHex;
    ctx.font = '800 15px "Montserrat", sans-serif';
    ctx.textAlign = 'left';
    ctx.textBaseline = 'top';
    ctx.fillText(String(sc.metaLabel1 || 'TITIK BERANGKAT').toUpperCase(), 494, fRowY + 4);

    mPts.forEach((pt, idx) => {
      const py = fRowY + 48 + idx * 46;
      drawSocialVectorIcon(ctx, 'check', 508, py, 13, '#16a34a', '#ffffff');
      ctx.fillStyle = '#0f172a';
      ctx.textBaseline = 'middle';
      ctx.font = '800 18px "Plus Jakarta Sans", sans-serif';
      ctx.fillText(pt, 532, py + 1, W - 564);
    });
    ctx.restore();

    drawWaveBand(ctx, W, H, H - (isSq ? 34 : 48), '#0284c7', '#38bdf8');
    drawPromoStamp(W, sc.promoStamp, brandHex, '#fde68a', pCardY - 38);
    if (!opts.exporting && sc.showSafeZone && ratio === '9:16') {
      drawSafeZoneOverlay(W, H);
    }
  }

  function renderScheduleFlyerStory(W, H, ratio, opts = {}) {
    const sc = state.sc;
    const isSq = ratio === '1:1';
    const isFeed = ratio === '4:5';
    const brandHex = sc.brandColor || '#059669';
    const rgb = hexToRgb(brandHex);

    // Proportions adapt across 9:16 (primary), 4:5 & 1:1
    const headerH = isSq ? 305 : (isFeed ? 400 : 565);
    const photoH = isSq ? 210 : (isFeed ? 285 : 445);
    const photoBot = headerH + photoH;
    const footH = isSq ? 96 : (isFeed ? 112 : 148);
    const footY = H - footH;

    // 1. White Lower Canvas
    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, W, H);

    // 2. Band 1: Bright Sky Tropical Header
    const hGrad = ctx.createLinearGradient(0, 0, 0, headerH);
    hGrad.addColorStop(0, '#bae6fd');
    hGrad.addColorStop(0.55, '#e0f2fe');
    hGrad.addColorStop(1, `rgba(${rgb.r},${rgb.g},${rgb.b},0.16)`);
    ctx.fillStyle = hGrad;
    ctx.fillRect(0, 0, W, headerH + 30);

    // Soft bright sun/clouds
    ctx.save();
    ctx.fillStyle = 'rgba(255,255,255,0.68)';
    ctx.beginPath();
    ctx.arc(130, 80, 95, 0, Math.PI * 2);
    ctx.arc(W - 95, 110, 120, 0, Math.PI * 2);
    ctx.fill();
    ctx.restore();

    // Circular Logo Badge Top-Center
    const logoR = isSq ? 28 : (isFeed ? 34 : 44);
    const logoCY = isSq ? 46 : (isFeed ? 54 : 74);
    ctx.save();
    ctx.shadowColor = 'rgba(15,23,42,0.16)';
    ctx.shadowBlur = 14;
    ctx.fillStyle = '#ffffff';
    ctx.beginPath();
    ctx.arc(W / 2, logoCY, logoR, 0, Math.PI * 2);
    ctx.fill();
    ctx.shadowColor = 'transparent';
    ctx.strokeStyle = brandHex;
    ctx.lineWidth = 3;
    ctx.stroke();
    if (logoImg) {
      drawLogoContain(ctx, logoImg, W / 2 - logoR * 0.72, logoCY - logoR * 0.72, logoR * 1.44, logoR * 1.44);
    } else {
      ctx.fillStyle = brandHex;
      ctx.font = '900 18px "Montserrat", sans-serif';
      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      ctx.fillText(shortBrand.slice(0, 4).toUpperCase(), W / 2, logoCY);
    }
    ctx.restore();

    // Yellow Top Pill: Badge + Duration
    const badgeLine = [String(sc.badge || 'OPEN TRIP').trim(), String(sc.duration || '').trim()].filter(Boolean).join(' • ').toUpperCase();
    const pillY = logoCY + logoR + (isSq ? 12 : 18);
    ctx.save();
    ctx.font = `900 ${isSq ? 18 : 22}px "Montserrat", "Plus Jakarta Sans", sans-serif`;
    const pw = Math.min(W - 140, Math.max(240, ctx.measureText(badgeLine).width + 54));
    ctx.fillStyle = '#facc15';
    roundRectPath(ctx, (W - pw) / 2, pillY, pw, isSq ? 34 : 42, 999);
    ctx.fill();
    ctx.strokeStyle = '#ffffff';
    ctx.lineWidth = 2.5;
    ctx.stroke();
    ctx.fillStyle = '#0f172a';
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.fillText(badgeLine, W / 2, pillY + (isSq ? 17 : 21), pw - 32);

    // Giant Bold Outlined Script/Display Title (auto-scale cleanly if title is long)
    const titleStr = String(sc.title || 'Pulau Pari').trim();
    const isLongTitle = titleStr.length > 16;
    const tY = pillY + (isSq ? 40 : (isFeed ? 52 : 62));
    const tSize = isLongTitle
      ? (isSq ? 50 : (isFeed ? 62 : 76))
      : (isSq ? 66 : (isFeed ? 86 : 110));
    ctx.font = isLongTitle
      ? `700 ${tSize}px "Fredoka", "Montserrat", sans-serif`
      : `${tSize}px "Pacifico", "Fredoka", cursive`;
    ctx.textBaseline = 'top';
    drawOutlinedText(ctx, titleStr, W / 2, isLongTitle ? tY + 12 : tY, W - 96, '#ffffff', brandHex, isSq ? 11 : 16, 'rgba(0,0,0,0.22)');

    // Sparkle accents next to title
    const drawSparkle = (sx, sy, sr) => {
      ctx.fillStyle = '#ffffff';
      ctx.beginPath();
      ctx.moveTo(sx, sy - sr);
      ctx.quadraticCurveTo(sx, sy, sx + sr, sy);
      ctx.quadraticCurveTo(sx, sy, sx, sy + sr);
      ctx.quadraticCurveTo(sx, sy, sx - sr, sy);
      ctx.quadraticCurveTo(sx, sy, sx, sy - sr);
      ctx.fill();
    };
    drawSparkle(118, tY + 24, 15);
    drawSparkle(W - 118, tY + 38, 17);

    // Location / Subtitle Pill with Vector Pin
    const locTxt = String(sc.scriptTop || 'Kepulauan Seribu, Jakarta').trim();
    if (locTxt) {
      const locY = tY + tSize + (isSq ? 18 : (isFeed ? 28 : 42));
      ctx.font = `700 ${isSq ? 18 : 22}px "Plus Jakarta Sans", sans-serif`;
      const lw = Math.min(W - 140, Math.max(260, ctx.measureText(locTxt).width + 78));
      const lh = isSq ? 36 : 44;
      const lx = (W - lw) / 2;
      ctx.fillStyle = '#ffffff';
      roundRectPath(ctx, lx, locY, lw, lh, 999);
      ctx.fill();
      ctx.strokeStyle = `rgba(${rgb.r},${rgb.g},${rgb.b},0.28)`;
      ctx.lineWidth = 1.5;
      ctx.stroke();
      drawSocialVectorIcon(ctx, 'pin', lx + 26, locY + lh / 2, 12, '#ef4444', '#ef4444');
      ctx.fillStyle = '#0f172a';
      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      ctx.fillText(locTxt, W / 2 + 10, locY + lh / 2 + 1, lw - 62);
    }
    ctx.restore();

    // 3. Band 2: Central Hero Photo Band with Curved Wave Cutout into White Info Zone
    if (scBgImg) {
      drawCoverImage(ctx, scBgImg, 0, headerH, W, photoH, sc.focusY);
    } else {
      const pGrad = ctx.createLinearGradient(0, headerH, W, photoBot);
      pGrad.addColorStop(0, '#0284c7');
      pGrad.addColorStop(0.5, '#06b6d4');
      pGrad.addColorStop(1, brandHex);
      ctx.fillStyle = pGrad;
      ctx.fillRect(0, headerH, W, photoH);
      ctx.fillStyle = 'rgba(255,255,255,0.75)';
      ctx.font = '700 22px "Plus Jakarta Sans", sans-serif';
      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      ctx.fillText('Upload Foto Wisata / Armada di Panel Kiri', W / 2, headerH + photoH / 2);
    }

    // Seasonal Promo Ribbon bridging Header & Photo
    if (String(sc.seasonalBanner || '').trim()) {
      drawSeasonalRibbon(ctx, W, headerH + 4, sc.seasonalBanner, isSq);
    }

    // Curved White Wave Divider at bottom of Hero Photo
    drawWaveBand(ctx, W, photoBot + 4, photoBot - (isSq ? 24 : 36), '#ffffff', `rgba(${rgb.r},${rgb.g},${rgb.b},0.24)`);

    // 4. Band 3: Lower Info Section (Dual Price Cards + Destinasi/Jadwal/Include)
    const infoTop = photoBot + (isSq ? 8 : 14);
    const padX = 44;
    const innerW = W - padX * 2;

    // 4A. Dual Price Cards Row
    const pCardH = isSq ? 112 : (isFeed ? 132 : 176);
    const pGap = 24;
    const pW = (innerW - pGap) / 2;
    const priceCards = [
      { title: sc.opt1Title || 'PELABUHAN ANGKE', sub: sc.opt1Sub || 'Kapal Tradisional', price: sc.opt1Price || 'Rp 390.000/orang' },
      { title: sc.opt2Title || 'DERMAGA SPEEDBOAT', sub: sc.opt2Sub || 'Marina / Sunda Kelapa', price: sc.opt2Price || 'Rp 800.000/orang' },
    ];

    priceCards.forEach((pc, idx) => {
      const px = padX + idx * (pW + pGap);
      const py = infoTop;
      const headH = isSq ? 36 : (isFeed ? 40 : 48);

      ctx.save();
      ctx.shadowColor = 'rgba(15,23,42,0.08)';
      ctx.shadowBlur = 16;
      ctx.shadowOffsetY = 5;
      ctx.fillStyle = '#f8fafc';
      roundRectPath(ctx, px, py, pW, pCardH, 20);
      ctx.fill();
      ctx.shadowColor = 'transparent';
      ctx.strokeStyle = brandHex;
      ctx.lineWidth = 2.5;
      ctx.stroke();

      // Clip top header bar cleanly
      ctx.save();
      roundRectPath(ctx, px, py, pW, pCardH, 20);
      ctx.clip();
      ctx.fillStyle = idx === 0 ? brandHex : shadeHex(brandHex, -12);
      ctx.fillRect(px, py, pW, headH);
      ctx.restore();

      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      ctx.fillStyle = '#ffffff';
      ctx.font = `900 ${isSq ? 16 : 19}px "Montserrat", "Plus Jakarta Sans", sans-serif`;
      ctx.fillText(String(pc.title).toUpperCase(), px + pW / 2, py + headH / 2 + 1, pW - 24);

      ctx.fillStyle = '#0f172a';
      ctx.font = `800 ${isSq ? 27 : (isFeed ? 31 : 36)}px "Fredoka", "Montserrat", sans-serif`;
      ctx.fillText(String(pc.price || ''), px + pW / 2, py + headH + Math.round((pCardH - headH) * 0.42), pW - 24);

      if (pc.sub) {
        ctx.fillStyle = '#475569';
        ctx.font = `600 ${isSq ? 14 : 16}px "Plus Jakarta Sans", sans-serif`;
        ctx.fillText(pc.sub, px + pW / 2, py + pCardH - (isSq ? 18 : 22), pW - 24);
      }
      ctx.restore();
    });

    // 4B. Destinasi Favorit (Left Box) + Jadwal & Include (Right Column)
    const subTop = infoTop + pCardH + (isSq ? 14 : 22);
    const subBot = footY - (isSq ? 14 : 24);
    const subH = Math.max(150, subBot - subTop);
    const leftW = Math.round(innerW * 0.54);
    const rightX = padX + leftW + 22;
    const rightW = padX + innerW - rightX;

    // Left Destinasi Card
    ctx.save();
    ctx.fillStyle = '#ffffff';
    roundRectPath(ctx, padX, subTop, leftW, subH, 20);
    ctx.fill();
    ctx.strokeStyle = `rgba(${rgb.r},${rgb.g},${rgb.b},0.35)`;
    ctx.lineWidth = 2;
    ctx.stroke();

    const destHeadTxt = String(sc.cardHeading || 'DESTINASI FAVORIT').toUpperCase();
    ctx.fillStyle = brandHex;
    roundRectPath(ctx, padX + 18, subTop + 16, Math.min(leftW - 36, 320), isSq ? 32 : 38, 999);
    ctx.fill();
    ctx.fillStyle = '#ffffff';
    ctx.font = `800 ${isSq ? 15 : 17}px "Montserrat", sans-serif`;
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.fillText(destHeadTxt, padX + 18 + Math.min(leftW - 36, 320) / 2, subTop + 16 + (isSq ? 16 : 19), Math.min(leftW - 56, 300));

    const maxItems = isSq ? 4 : 5;
    const listItems = String(sc.rowsText || '').split(/\r?\n/).map((s) => s.split('|')[0].trim()).filter(Boolean).slice(0, maxItems);
    const listStartY = subTop + (isSq ? 60 : 72);
    const itemStep = Math.floor((subH - (listStartY - subTop) - 14) / Math.max(1, listItems.length));

    listItems.forEach((it, idx) => {
      const iy = listStartY + idx * itemStep;
      const rowMid = iy + Math.round(itemStep * 0.44);
      if (idx === 0) {
        const hlH = Math.min(44, Math.max(32, itemStep - 8));
        ctx.fillStyle = '#fef08a';
        roundRectPath(ctx, padX + 18, rowMid - hlH / 2, leftW - 36, hlH, 10);
        ctx.fill();
      }
      drawSocialVectorIcon(ctx, 'check', padX + 36, rowMid, 11, brandHex, '#ffffff');
      ctx.fillStyle = '#0f172a';
      ctx.textAlign = 'left';
      ctx.textBaseline = 'middle';
      ctx.font = `700 ${isSq ? 17 : (isFeed ? 19 : 22)}px "Plus Jakarta Sans", sans-serif`;
      ctx.fillText(it, padX + 58, rowMid + 1, leftW - 78);
    });
    ctx.restore();

    // Right Column: Jadwal + Include + Highlight Note + CTA Pill
    ctx.save();
    ctx.fillStyle = '#facc15';
    roundRectPath(ctx, rightX, subTop, Math.min(rightW, 250), isSq ? 32 : 38, 999);
    ctx.fill();
    ctx.fillStyle = '#0f172a';
    ctx.font = `800 ${isSq ? 15 : 17}px "Montserrat", sans-serif`;
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.fillText(String(sc.metaLabel1 || 'JADWAL').toUpperCase(), rightX + Math.min(rightW, 250) / 2, subTop + (isSq ? 16 : 19), Math.min(rightW - 20, 230));

    const mPts = splitMeetingPoints(sc.meetingPoint);
    mPts.forEach((pt, idx) => {
      const py = subTop + (isSq ? 50 : 62) + idx * (isSq ? 32 : 42);
      ctx.fillStyle = brandHex;
      ctx.beginPath();
      ctx.arc(rightX + 10, py, 6, 0, Math.PI * 2);
      ctx.fill();
      ctx.fillStyle = '#0f172a';
      ctx.textAlign = 'left';
      ctx.textBaseline = 'middle';
      ctx.font = `700 ${isSq ? 16 : (isFeed ? 17 : 19)}px "Plus Jakarta Sans", sans-serif`;
      ctx.fillText(pt, rightX + 26, py + 1, rightW - 30);
    });

    const incY = subTop + (isSq ? 114 : (isFeed ? 142 : 168));
    const ctaBtnH = isSq ? 40 : 48;
    const incH = Math.max(54, subBot - ctaBtnH - 14 - incY);
    if (incH >= 54) {
      ctx.fillStyle = `rgba(${rgb.r},${rgb.g},${rgb.b},0.08)`;
      roundRectPath(ctx, rightX, incY, rightW, incH, 16);
      ctx.fill();
      ctx.strokeStyle = `rgba(${rgb.r},${rgb.g},${rgb.b},0.22)`;
      ctx.lineWidth = 1.2;
      ctx.stroke();

      ctx.fillStyle = brandHex;
      ctx.font = '800 15px "Montserrat", sans-serif';
      ctx.textAlign = 'left';
      ctx.textBaseline = 'top';
      ctx.fillText(String(sc.metaLabel2 || 'INCLUDE').toUpperCase(), rightX + 16, incY + 14);

      ctx.fillStyle = '#1e293b';
      ctx.font = `600 ${isSq ? 14 : 18}px "Plus Jakarta Sans", sans-serif`;
      const fLines = wrapTextLines(ctx, sc.facilities || '', rightW - 32, isSq ? 2 : 4);
      let fy = incY + 40;
      fLines.forEach((ln) => {
        ctx.fillText(ln, rightX + 16, fy, rightW - 32);
        fy += isSq ? 21 : 27;
      });

      if (incH >= 150) {
        const badgeY = incY + incH - 42;
        ctx.fillStyle = '#ffffff';
        roundRectPath(ctx, rightX + 14, badgeY, rightW - 28, 30, 8);
        ctx.fill();
        ctx.fillStyle = brandHex;
        ctx.font = '800 14px "Plus Jakarta Sans", sans-serif';
        ctx.textBaseline = 'middle';
        ctx.fillText('✓ Tanpa Minimal Orang • Siap Berangkat', rightX + 26, badgeY + 15, rightW - 52);
      }
    }

    const ctaY = subBot - ctaBtnH;
    const ctaGrad = ctx.createLinearGradient(rightX, ctaY, rightX + rightW, ctaY);
    ctaGrad.addColorStop(0, '#f97316');
    ctaGrad.addColorStop(1, '#ef4444');
    ctx.fillStyle = ctaGrad;
    roundRectPath(ctx, rightX, ctaY, rightW, ctaBtnH, 999);
    ctx.fill();
    ctx.fillStyle = '#ffffff';
    ctx.font = `900 ${isSq ? 16 : 19}px "Montserrat", sans-serif`;
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.fillText(String(sc.footerCta || 'BOOK NOW').toUpperCase(), rightX + rightW / 2, ctaY + ctaBtnH / 2 + 1, rightW - 24);
    ctx.restore();

    // 5. Band 4: Solid Curved Bottom Contact Bar (WA | TikTok | IG)
    drawWaveBand(ctx, W, H, footY - 12, brandHex, shadeHex(brandHex, 10));
    const pills = [
      { kind: 'wa', text: waNum },
      { kind: 'tiktok', text: sc.socialTiktok || ('@' + brandHandle) },
      { kind: 'ig', text: sc.socialIg || ('@' + brandHandle) },
    ];
    const pillGap = 18;
    const cPillW = Math.floor((innerW - pillGap * 2) / 3);
    const cPillH = isSq ? 46 : 54;
    const cPillY = footY + Math.round((footH - cPillH) / 2);

    pills.forEach((pl, idx) => {
      const px = padX + idx * (cPillW + pillGap);
      ctx.save();
      ctx.fillStyle = 'rgba(255,255,255,0.16)';
      roundRectPath(ctx, px, cPillY, cPillW, cPillH, 999);
      ctx.fill();
      ctx.strokeStyle = 'rgba(255,255,255,0.85)';
      ctx.lineWidth = 2;
      ctx.stroke();

      drawSocialVectorIcon(ctx, pl.kind, px + 26, cPillY + cPillH / 2, 13, '#ffffff', brandHex);
      ctx.fillStyle = '#ffffff';
      ctx.textAlign = 'left';
      ctx.textBaseline = 'middle';
      ctx.font = `700 ${isSq ? 15 : 17}px "Plus Jakarta Sans", sans-serif`;
      ctx.fillText(pl.text, px + 48, cPillY + cPillH / 2 + 1, cPillW - 60);
      ctx.restore();
    });

    drawPromoStamp(W, sc.promoStamp, brandHex, '#fde68a', headerH + 18);
    if (!opts.exporting && sc.showSafeZone && ratio === '9:16') {
      drawSafeZoneOverlay(W, H);
    }
  }

  function renderSchedulePoster(opts = {}) {
    const { W, H, ratio } = getScheduleDims();
    canvas.width = W;
    canvas.height = H;
    const sc = state.sc;
    const theme = sc.theme || 'clean_light';
    if (theme === 'tropical_glass') {
      renderScheduleTropicalGlass(W, H, ratio, opts);
      return;
    }
    if (theme === 'tropical_split') {
      renderScheduleTropicalSplit(W, H, ratio, opts);
      return;
    }
    if (theme === 'flyer_story') {
      renderScheduleFlyerStory(W, H, ratio, opts);
      return;
    }
    const isDark = theme === 'dark_gold';
    const isPromo = theme === 'promo_bold';
    const isGrid = theme === 'modern_grid';
    const brandHex = sc.brandColor || '#9E3F3B';
    const rgb = hexToRgb(brandHex);

    // Base Background
    if (isDark) {
      const bg = ctx.createLinearGradient(0, 0, W, H);
      bg.addColorStop(0, '#080E1A');
      bg.addColorStop(1, '#111B2E');
      ctx.fillStyle = bg;
      ctx.fillRect(0, 0, W, H);
    } else {
      ctx.fillStyle = '#FAF7F2';
      ctx.fillRect(0, 0, W, H);
    }

    // Proportions by Aspect Ratio
    const heroH = ratio === '1:1' ? 355 : (ratio === '9:16' ? 620 : 495);
    const footH = ratio === '1:1' ? 92 : (ratio === '9:16' ? 120 : 108);
    const footY = H - footH;
    const cardY = heroH - (ratio === '1:1' ? 42 : 66);
    const cardH = footY - (ratio === '1:1' ? 22 : 28) - cardY;

    // 1. Hero Area
    if (scBgImg) {
      drawCoverImage(ctx, scBgImg, 0, 0, W, heroH, sc.focusY);
    } else {
      const grad = ctx.createLinearGradient(0, 0, W, heroH);
      if (isDark) {
        grad.addColorStop(0, '#061422');
        grad.addColorStop(0.6, '#0c233c');
        grad.addColorStop(1, shadeHex(brandHex, -12));
      } else if (isPromo) {
        grad.addColorStop(0, shadeHex(brandHex, -14));
        grad.addColorStop(1, shadeHex(brandHex, 6));
      } else {
        grad.addColorStop(0, '#072a3d');
        grad.addColorStop(0.55, '#0b5375');
        grad.addColorStop(1, '#0f766e');
      }
      ctx.fillStyle = grad;
      ctx.fillRect(0, 0, W, heroH);
    }

    const scrim = ctx.createLinearGradient(0, 0, 0, heroH);
    scrim.addColorStop(0, isPromo ? 'rgba(10,16,28,0.62)' : 'rgba(6,20,34,0.82)');
    scrim.addColorStop(0.6, isPromo ? 'rgba(10,16,28,0.28)' : 'rgba(6,20,34,0.56)');
    scrim.addColorStop(1, 'rgba(6,20,34,0.86)');
    ctx.fillStyle = scrim;
    ctx.fillRect(0, 0, W, heroH);

    // Top bar: Logo + Handle | Pill Badge
    const padX = 50;
    const barY = ratio === '1:1' ? 28 : (ratio === '9:16' ? 54 : 36);
    ctx.save();
    if (logoWhiteCanvas) {
      drawLogoContain(ctx, logoWhiteCanvas, padX, barY, 28, 28);
    }
    ctx.font = '700 18px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillStyle = 'rgba(255,255,255,0.92)';
    ctx.textBaseline = 'middle';
    ctx.textAlign = 'left';
    let lx = padX + (logoWhiteCanvas ? 38 : 0);
    for (const ch of [...brandHandle.toLowerCase()]) {
      ctx.fillText(ch, lx, barY + 14);
      lx += ctx.measureText(ch).width + 2.8;
    }

    const badgeTxt = String(sc.badge || 'INFO & TARIF').trim().toUpperCase();
    if (badgeTxt) {
      ctx.font = '900 17px "Plus Jakarta Sans", "Segoe UI", sans-serif';
      const bw = measureSpacedText(ctx, badgeTxt, 1.8) + 40;
      const bh = 38;
      const bx = W - padX - bw;
      ctx.fillStyle = '#fde68a';
      roundRectPath(ctx, bx, barY - 5, bw, bh, 999);
      ctx.fill();
      ctx.fillStyle = '#0f172a';
      drawSpacedText(ctx, badgeTxt, bx + bw / 2, barY + 14, 1.8);
    }

    // Center Hero Headlines
    let cy = barY + (ratio === '1:1' ? 46 : (ratio === '9:16' ? 92 : 60));
    const scScript = String(sc.scriptTop || '').trim();
    if (scScript) {
      ctx.font = `${ratio === '1:1' ? 46 : 58}px "Great Vibes", "Cormorant Garamond", cursive`;
      ctx.fillStyle = '#fde68a';
      ctx.textAlign = 'center';
      ctx.textBaseline = 'top';
      ctx.shadowColor = 'rgba(0,0,0,0.45)';
      ctx.shadowBlur = 16;
      ctx.fillText(scScript, W / 2, cy, W - 100);
      cy += ratio === '1:1' ? 46 : 60;
    }

    const scTitle = String(sc.title || 'LAYANAN TRANSPORT').trim().toUpperCase();
    const titleSize = ratio === '1:1' ? 64 : (ratio === '9:16' ? 86 : 76);
    ctx.font = isPromo
      ? `900 ${titleSize - 4}px "Montserrat", "Plus Jakarta Sans", sans-serif`
      : `800 ${titleSize}px "Playfair Display", Georgia, serif`;
    ctx.fillStyle = '#ffffff';
    ctx.textAlign = 'center';
    ctx.textBaseline = 'top';
    ctx.shadowColor = 'rgba(0,0,0,0.5)';
    ctx.shadowBlur = 22;
    ctx.fillText(scTitle, W / 2, cy, W - 96);
    cy += Math.round(titleSize * 1.12);

    const scDur = String(sc.duration || '').trim().toUpperCase();
    if (scDur) {
      ctx.font = `700 ${ratio === '1:1' ? 18 : 21}px "Plus Jakarta Sans", "Segoe UI", sans-serif`;
      ctx.fillStyle = '#e2e8f0';
      ctx.shadowBlur = 10;
      ctx.textBaseline = 'middle';
      ctx.fillText(scDur, W / 2, cy + 12, W - 110);
      cy += ratio === '1:1' ? 30 : 38;
    }

    const scPrice = String(sc.priceLine || '').trim();
    const scStrike = String(sc.strikePrice || '').trim();
    if (scPrice || scStrike) {
      if (isPromo) {
        ctx.font = '900 25px "Montserrat", "Plus Jakarta Sans", sans-serif';
        const priceW = scPrice ? ctx.measureText(scPrice).width + 48 : 0;
        const ph = 46;
        let totalBlockW = priceW;
        let strikeW = 0;
        if (scStrike) {
          ctx.font = '700 22px "Plus Jakarta Sans", sans-serif';
          strikeW = ctx.measureText(scStrike).width;
          totalBlockW += strikeW + 22;
        }
        let sx = (W - totalBlockW) / 2;
        if (scStrike) {
          ctx.font = '700 22px "Plus Jakarta Sans", sans-serif';
          ctx.fillStyle = 'rgba(255,255,255,0.82)';
          ctx.textAlign = 'left';
          ctx.textBaseline = 'middle';
          ctx.fillText(scStrike, sx, cy + 4 + ph / 2);
          ctx.strokeStyle = '#fde68a';
          ctx.lineWidth = 3;
          ctx.beginPath();
          ctx.moveTo(sx - 4, cy + 4 + ph / 2);
          ctx.lineTo(sx + strikeW + 4, cy + 4 + ph / 2);
          ctx.stroke();
          sx += strikeW + 22;
        }
        if (scPrice) {
          ctx.shadowColor = 'rgba(0,0,0,0.3)';
          ctx.shadowBlur = 14;
          ctx.fillStyle = '#fde68a';
          roundRectPath(ctx, sx, cy + 4, priceW, ph, 999);
          ctx.fill();
          ctx.shadowColor = 'transparent';
          ctx.fillStyle = '#0f172a';
          ctx.font = '900 25px "Montserrat", "Plus Jakarta Sans", sans-serif';
          ctx.textAlign = 'center';
          ctx.textBaseline = 'middle';
          ctx.fillText(scPrice, sx + priceW / 2, cy + 4 + ph / 2 + 1, priceW - 20);
        }
      } else {
        const comb = scStrike ? `${scStrike} → ` : '';
        ctx.font = `700 ${ratio === '1:1' ? 36 : 42}px "Cormorant Garamond", Georgia, serif`;
        const wMain = scPrice ? ctx.measureText(scPrice).width : 0;
        ctx.font = `700 26px "Plus Jakarta Sans", sans-serif`;
        const wStrike = scStrike ? ctx.measureText(scStrike).width + 20 : 0;
        let px = (W - (wStrike + wMain)) / 2;
        if (scStrike) {
          const sw = ctx.measureText(scStrike).width;
          ctx.fillStyle = 'rgba(241,245,249,0.75)';
          ctx.textAlign = 'left';
          ctx.textBaseline = 'top';
          ctx.fillText(scStrike, px, cy + 10);
          ctx.strokeStyle = '#ef4444';
          ctx.lineWidth = 3.5;
          ctx.beginPath();
          ctx.moveTo(px - 4, cy + 24);
          ctx.lineTo(px + sw + 4, cy + 24);
          ctx.stroke();
          px += sw + 20;
        }
        if (scPrice) {
          ctx.font = `700 ${ratio === '1:1' ? 36 : 42}px "Cormorant Garamond", Georgia, serif`;
          ctx.fillStyle = '#fde68a';
          ctx.textAlign = scStrike ? 'left' : 'center';
          ctx.textBaseline = 'top';
          ctx.fillText(scPrice, scStrike ? px : W / 2, cy, W - 100);
        }
      }
    }
    ctx.restore();

    // 2. Main Schedule / Tariff / Fleet Card
    const cardX = 44;
    const cardW = W - cardX * 2;
    ctx.save();
    ctx.shadowColor = isDark ? 'rgba(0,0,0,0.5)' : 'rgba(15,23,42,0.14)';
    ctx.shadowBlur = 32;
    ctx.shadowOffsetY = 12;
    ctx.fillStyle = isDark ? '#111B2E' : '#ffffff';
    roundRectPath(ctx, cardX, cardY, cardW, cardH, 24);
    ctx.fill();
    ctx.shadowColor = 'transparent';
    ctx.strokeStyle = isDark ? 'rgba(253,230,138,0.28)' : `rgba(${rgb.r},${rgb.g},${rgb.b},0.16)`;
    ctx.lineWidth = isDark || isPromo ? 2 : 1.5;
    ctx.stroke();

    // Card Section Header
    const cardHead = String(sc.cardHeading || 'DAFTAR TARIF & LAYANAN').toUpperCase();
    ctx.fillStyle = isDark ? '#fde68a' : shadeHex(brandHex, -6);
    ctx.font = '800 18px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.textAlign = 'left';
    ctx.textBaseline = 'middle';
    ctx.fillText(cardHead, cardX + 34, cardY + 34, cardW - 68);
    ctx.fillStyle = isDark ? 'rgba(253,230,138,0.18)' : `rgba(${rgb.r},${rgb.g},${rgb.b},0.14)`;
    ctx.fillRect(cardX + 34, cardY + 58, cardW - 68, 2);

    // Bottom Meta Info Box inside Card
    const metaBoxH = ratio === '1:1' ? 84 : 96;
    const metaBoxY = cardY + cardH - metaBoxH - 18;
    ctx.fillStyle = isDark ? '#0B1322' : '#FAF7F2';
    roundRectPath(ctx, cardX + 26, metaBoxY, cardW - 52, metaBoxH, 16);
    ctx.fill();
    ctx.strokeStyle = isDark ? 'rgba(253,230,138,0.18)' : `rgba(${rgb.r},${rgb.g},${rgb.b},0.16)`;
    ctx.lineWidth = 1;
    ctx.stroke();

    const lbl1 = String(sc.metaLabel1 || 'LAYANAN').trim().toUpperCase();
    const lbl2 = String(sc.metaLabel2 || 'FASILITAS').trim().toUpperCase();
    ctx.textAlign = 'left';
    ctx.textBaseline = 'middle';
    ctx.fillStyle = isDark ? '#fde68a' : brandHex;
    ctx.font = '800 17px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillText(`${lbl1}:  ` + String(sc.meetingPoint || '-'), cardX + 46, metaBoxY + Math.round(metaBoxH * 0.34), cardW - 92);
    ctx.fillStyle = isDark ? '#cbd5e1' : '#475569';
    ctx.font = '600 17px "Plus Jakarta Sans", "Segoe UI", sans-serif';
    ctx.fillText(`${lbl2}:  ` + String(sc.facilities || '-'), cardX + 46, metaBoxY + Math.round(metaBoxH * 0.70), cardW - 92);

    // Rows Area
    const maxRows = ratio === '1:1' ? 6 : 8;
    const rawRows = String(sc.rowsText || '').split(/\r?\n/).map((r) => r.trim()).filter(Boolean).slice(0, maxRows);
    const listTop = cardY + 72;
    const listAvailH = Math.max(120, metaBoxY - 12 - listTop);

    if (!rawRows.length) {
      ctx.fillStyle = '#94a3b8';
      ctx.font = '600 21px "Plus Jakarta Sans", "Segoe UI", sans-serif';
      ctx.textAlign = 'center';
      ctx.fillText('Tarik data dari DB (Travel / Bus / Wisata) atau ketik baris di panel kiri', W / 2, listTop + listAvailH / 2);
    } else if (isGrid) {
      // MODERN 2-KOLOM GRID CARDS
      const cols = 2;
      const gGap = 14;
      const boxW = (cardW - 52 - gGap) / cols;
      const totalGridRows = Math.ceil(rawRows.length / cols);
      const boxH = Math.min(138, Math.floor((listAvailH - gGap * Math.max(0, totalGridRows - 1)) / totalGridRows));

      rawRows.forEach((line, idx) => {
        const parts = line.split('|').map((s) => s.trim());
        const cLeft = parts[0] || '';
        const cMid = parts[1] || '';
        const cRight = parts[2] || '';
        const colIdx = idx % cols;
        const rowIdx = Math.floor(idx / cols);
        const bx = cardX + 26 + colIdx * (boxW + gGap);
        const by = listTop + rowIdx * (boxH + gGap);

        ctx.fillStyle = '#f8fafc';
        roundRectPath(ctx, bx, by, boxW, boxH, 16);
        ctx.fill();
        ctx.strokeStyle = `rgba(${rgb.r},${rgb.g},${rgb.b},0.16)`;
        ctx.lineWidth = 1.2;
        ctx.stroke();

        // Top accent bar on card
        ctx.fillStyle = brandHex;
        roundRectPath(ctx, bx, by, boxW, 6, 4);
        ctx.fill();

        ctx.textAlign = 'left';
        ctx.textBaseline = 'top';
        ctx.fillStyle = '#0f172a';
        ctx.font = '800 20px "Plus Jakarta Sans", "Segoe UI", sans-serif';
        ctx.fillText(cLeft, bx + 18, by + 18, boxW - 36);

        if (cMid) {
          ctx.fillStyle = brandHex;
          ctx.font = '900 27px "Plus Jakarta Sans", "Segoe UI", sans-serif';
          ctx.fillText(cMid, bx + 18, by + Math.round(boxH * 0.44), boxW - 36);
        }
        if (cRight) {
          ctx.fillStyle = '#64748b';
          ctx.font = '700 15px "Plus Jakarta Sans", "Segoe UI", sans-serif';
          ctx.fillText(cRight, bx + 18, by + boxH - 26, boxW - 36);
        }
      });
    } else {
      // ROW LIST (clean_light / dark_gold / promo_bold)
      const rowCount = Math.max(1, rawRows.length);
      const rowH = Math.min(94, Math.floor(listAvailH / rowCount));
      const padV = Math.max(0, Math.floor((listAvailH - rowH * rowCount) / 2));

      rawRows.forEach((line, idx) => {
        const parts = line.split('|').map((s) => s.trim());
        const colLeft = parts[0] || '';
        const colMid = parts[1] || '';
        const colRight = parts[2] || '';
        const ry = listTop + padV + idx * rowH;

        if (idx % 2 === 0) {
          ctx.fillStyle = isDark ? 'rgba(255,255,255,0.04)' : 'rgba(248,250,252,0.95)';
          roundRectPath(ctx, cardX + 26, ry + 4, cardW - 52, rowH - 8, 14);
          ctx.fill();
        }

        // Left Pill
        ctx.font = '800 21px "Plus Jakarta Sans", "Segoe UI", sans-serif';
        const pillW = Math.min(430, Math.max(210, ctx.measureText(colLeft).width + 44));
        const pillH = Math.min(48, rowH - 16);
        ctx.fillStyle = isDark
          ? 'rgba(253,230,138,0.12)'
          : (isPromo ? brandHex : `rgba(${rgb.r},${rgb.g},${rgb.b},0.10)`);
        roundRectPath(ctx, cardX + 38, ry + (rowH - pillH) / 2, pillW, pillH, 12);
        ctx.fill();

        ctx.fillStyle = isDark ? '#fde68a' : (isPromo ? '#ffffff' : shadeHex(brandHex, -10));
        ctx.textAlign = 'left';
        ctx.textBaseline = 'middle';
        ctx.fillText(colLeft, cardX + 54, ry + rowH / 2, pillW - 32);

        // Right Status Pill
        let rightBound = cardX + cardW - 40;
        if (colRight) {
          const isFull = /penuh|full|habis/i.test(colRight);
          ctx.font = '700 16px "Plus Jakarta Sans", "Segoe UI", sans-serif';
          const stW = Math.min(230, ctx.measureText(colRight).width + 30);
          const stX = rightBound - stW;
          const stH = Math.min(36, rowH - 22);
          const stY = ry + (rowH - stH) / 2;
          ctx.fillStyle = isFull
            ? (isDark ? 'rgba(239,68,68,0.2)' : '#fee2e2')
            : (isDark ? 'rgba(16,185,129,0.2)' : '#dcfce7');
          roundRectPath(ctx, stX, stY, stW, stH, 999);
          ctx.fill();
          ctx.fillStyle = isFull ? (isDark ? '#fca5a5' : '#b91c1c') : (isDark ? '#6ee7b7' : '#15803d');
          ctx.textAlign = 'center';
          ctx.fillText(colRight, stX + stW / 2, ry + rowH / 2, stW - 16);
          rightBound = stX - 18;
        }

        // Price / Capacity Middle-Right
        if (colMid) {
          ctx.fillStyle = isDark ? '#fde68a' : '#0f172a';
          ctx.font = '800 26px "Plus Jakarta Sans", "Segoe UI", sans-serif';
          ctx.textAlign = 'right';
          ctx.fillText(colMid, rightBound, ry + rowH / 2, 230);
        }
      });
    }
    ctx.restore();

    // 3. Bottom Footer Bar
    drawFooterBrandBar(W, footY, footH, brandHex, brandNameFull, sc.footerCta, sc.footerSocial);

    // 4. Stempel Promo di pojok kanan kartu (bebas tabrakan teks hero) & Safe-Zone Preview
    drawPromoStamp(W, sc.promoStamp, brandHex, '#fde68a', cardY - 22);
    if (!opts.exporting && sc.showSafeZone && ratio === '9:16') {
      drawSafeZoneOverlay(W, H);
    }
  }

  // =========================================================================
  // RENDERER 4: CAROUSEL MULTI-SLIDE (4 SLIDE SEKALIGUS: 4:5 | 1:1)
  // =========================================================================
  function getCarouselDims() {
    const W = 1080;
    const ratio = state.cr.ratio || '4:5';
    const H = ratio === '1:1' ? 1080 : 1350;
    return { W, H, ratio, isSq: H === 1080 };
  }

  function drawCarouselDots(W, y, activeIdx, isDark) {
    const count = 4;
    const r = 6;
    const gap = 22;
    const tot = count * r * 2 + (count - 1) * (gap - r * 2);
    const startX = W / 2 - tot / 2 + r;
    for (let i = 0; i < count; i++) {
      ctx.save();
      ctx.beginPath();
      ctx.arc(startX + i * gap, y, i === activeIdx ? 8 : 5.5, 0, Math.PI * 2);
      ctx.fillStyle = i === activeIdx
        ? (isDark ? '#fde68a' : '#0f172a')
        : (isDark ? 'rgba(255,255,255,0.28)' : 'rgba(15,23,42,0.22)');
      ctx.fill();
      ctx.restore();
    }
  }

  function renderCarouselSlide(slideIdx = 0) {
    const idx = Math.max(0, Math.min(3, Number(slideIdx) || 0));
    const { W, H, isSq } = getCarouselDims();
    canvas.width = W;
    canvas.height = H;
    const cr = state.cr;
    const theme = cr.theme || 'editorial_light';
    const isDark = theme === 'executive_dark';
    const isBold = theme === 'bold_brand';
    const brandHex = cr.brandColor || cfg.brand_color || '#9E3F3B';
    const rgb = hexToRgb(brandHex);

    // Background per theme
    if (isDark) {
      const bg = ctx.createLinearGradient(0, 0, W, H);
      bg.addColorStop(0, '#070D19');
      bg.addColorStop(1, '#111B30');
      ctx.fillStyle = bg;
      ctx.fillRect(0, 0, W, H);
    } else if (isBold && idx === 0) {
      const bg = ctx.createLinearGradient(0, 0, W, H);
      bg.addColorStop(0, shadeHex(brandHex, -16));
      bg.addColorStop(1, brandHex);
      ctx.fillStyle = bg;
      ctx.fillRect(0, 0, W, H);
    } else {
      ctx.fillStyle = '#FAF7F2';
      ctx.fillRect(0, 0, W, H);
    }

    const padX = 56;
    const innerW = W - padX * 2;
    const footH = isSq ? 82 : 94;
    const footY = H - footH;

    // -----------------------------------------------------------------------
    // SLIDE 0: COVER HOOK
    // -----------------------------------------------------------------------
    if (idx === 0) {
      if (crCoverImg) {
        drawCoverImage(ctx, crCoverImg, 0, 0, W, H, cr.focusY);
        const sc = ctx.createLinearGradient(0, 0, 0, H);
        sc.addColorStop(0, 'rgba(7,14,26,0.72)');
        sc.addColorStop(0.5, 'rgba(7,14,26,0.58)');
        sc.addColorStop(1, 'rgba(7,14,26,0.92)');
        ctx.fillStyle = sc;
        ctx.fillRect(0, 0, W, H);
      } else if (!isBold && !isDark) {
        const bg = ctx.createLinearGradient(0, 0, W, H);
        bg.addColorStop(0, '#0f2942');
        bg.addColorStop(0.65, shadeHex(brandHex, -10));
        bg.addColorStop(1, '#0b1322');
        ctx.fillStyle = bg;
        ctx.fillRect(0, 0, W, H);
      }

      // Subtle frame line
      ctx.save();
      ctx.strokeStyle = 'rgba(253,230,138,0.28)';
      ctx.lineWidth = 2;
      roundRectPath(ctx, 32, 32, W - 64, H - 64, 24);
      ctx.stroke();

      // Top bar
      if (logoWhiteCanvas) drawLogoContain(ctx, logoWhiteCanvas, padX, 56, 40, 40);
      ctx.textAlign = 'left';
      ctx.textBaseline = 'middle';
      ctx.fillStyle = '#ffffff';
      ctx.font = '800 20px "Plus Jakarta Sans", sans-serif';
      ctx.fillText(brandNameFull, padX + (logoWhiteCanvas ? 54 : 0), 76, 540);

      const badge = String(cr.badge || 'INFO LAYANAN').toUpperCase();
      ctx.font = '900 17px "Plus Jakarta Sans", sans-serif';
      const bw = measureSpacedText(ctx, badge, 1.8) + 38;
      ctx.fillStyle = '#fde68a';
      roundRectPath(ctx, W - padX - bw, 56, bw, 40, 999);
      ctx.fill();
      ctx.fillStyle = '#0f172a';
      drawSpacedText(ctx, badge, W - padX - bw / 2, 76, 1.8);

      // Center Hook Headlines
      const lines = String(cr.hookTitle || 'MAU BERANGKAT\nNYAMAN?').split(/\r?\n/).map((s) => s.trim().toUpperCase()).filter(Boolean);
      const fSize = isSq ? (lines.length > 2 ? 70 : 82) : (lines.length > 2 ? 84 : 96);
      const lineH = Math.round(fSize * 1.08);
      const blockH = lines.length * lineH;
      let hy = Math.round(H * 0.44 - blockH / 2);

      ctx.font = `900 ${fSize}px "Montserrat", "Plus Jakarta Sans", sans-serif`;
      ctx.fillStyle = '#ffffff';
      ctx.textAlign = 'left';
      ctx.textBaseline = 'top';
      ctx.shadowColor = 'rgba(0,0,0,0.45)';
      ctx.shadowBlur = 24;
      lines.forEach((ln, i) => {
        ctx.fillStyle = i === lines.length - 1 ? '#fde68a' : '#ffffff';
        ctx.fillText(ln, padX, hy + i * lineH, innerW);
      });

      const subStr = String(cr.hookSub || '').trim();
      if (subStr) {
        ctx.shadowBlur = 12;
        ctx.fillStyle = '#e2e8f0';
        ctx.font = `600 ${isSq ? 24 : 27}px "Plus Jakarta Sans", sans-serif`;
        const subLines = wrapTextLines(ctx, subStr, innerW, 2);
        let sy = hy + blockH + 24;
        subLines.forEach((ln) => {
          ctx.fillText(ln, padX, sy, innerW);
          sy += 36;
        });
      }

      // Swipe Pill Bottom + Dots
      const swTxt = String(cr.swipeText || 'GESER →').toUpperCase();
      ctx.shadowColor = 'transparent';
      ctx.font = '800 19px "Plus Jakarta Sans", sans-serif';
      const swW = Math.min(innerW, measureSpacedText(ctx, swTxt, 1.6) + 56);
      ctx.fillStyle = 'rgba(255,255,255,0.14)';
      roundRectPath(ctx, padX, H - 148, swW, 52, 999);
      ctx.fill();
      ctx.strokeStyle = 'rgba(253,230,138,0.6)';
      ctx.lineWidth = 1.5;
      ctx.stroke();
      ctx.fillStyle = '#fde68a';
      ctx.textBaseline = 'middle';
      drawSpacedText(ctx, swTxt, padX + swW / 2, H - 122, 1.6);

      ctx.textAlign = 'right';
      ctx.fillStyle = 'rgba(255,255,255,0.75)';
      ctx.font = '800 22px "Montserrat", sans-serif';
      ctx.fillText('01 / 04', W - padX, H - 122);
      ctx.restore();
      return;
    }

    // Common Header Slides 1..3
    ctx.save();
    if (isBold) {
      ctx.fillStyle = brandHex;
      ctx.fillRect(0, 0, W, 14);
    }
    const topLogo = isDark ? logoWhiteCanvas : logoImg;
    if (topLogo) drawLogoContain(ctx, topLogo, padX, 42, 44, 44);
    ctx.textAlign = 'left';
    ctx.textBaseline = 'middle';
    ctx.fillStyle = isDark ? '#ffffff' : '#0f172a';
    ctx.font = '800 19px "Plus Jakarta Sans", sans-serif';
    ctx.fillText(brandNameFull, padX + (topLogo ? 56 : 0), 56, 540);
    ctx.fillStyle = isDark ? '#94a3b8' : '#64748b';
    ctx.font = '600 15px "Plus Jakarta Sans", sans-serif';
    ctx.fillText('@' + brandHandle + ' • ' + brandWebsite, padX + (topLogo ? 56 : 0), 80, 540);

    // Slide Page Pill `02 / 04`
    ctx.font = '900 18px "Montserrat", sans-serif';
    ctx.fillStyle = isDark ? 'rgba(253,230,138,0.16)' : `rgba(${rgb.r},${rgb.g},${rgb.b},0.10)`;
    roundRectPath(ctx, W - padX - 110, 44, 110, 40, 999);
    ctx.fill();
    ctx.fillStyle = isDark ? '#fde68a' : brandHex;
    ctx.textAlign = 'center';
    ctx.fillText(`0${idx + 1} / 04`, W - padX - 55, 64);

    // Section Title
    const titleStr = idx === 1 ? cr.s2Title : (idx === 2 ? cr.s3Title : cr.s4Title);
    const subStr = idx === 1 ? cr.s2Sub : (idx === 2 ? cr.s3Sub : '');
    ctx.textAlign = 'left';
    ctx.textBaseline = 'top';
    ctx.fillStyle = isDark ? '#fde68a' : '#0f172a';
    ctx.font = `900 ${isSq ? 42 : 48}px "Montserrat", "Plus Jakarta Sans", sans-serif`;
    ctx.fillText(String(titleStr || '').toUpperCase(), padX, 116, innerW);

    if (subStr) {
      ctx.fillStyle = isDark ? '#cbd5e1' : '#475569';
      ctx.font = '600 22px "Plus Jakarta Sans", sans-serif';
      ctx.fillText(subStr, padX, isSq ? 168 : 176, innerW);
    }
    ctx.fillStyle = isDark ? 'rgba(253,230,138,0.22)' : `rgba(${rgb.r},${rgb.g},${rgb.b},0.18)`;
    ctx.fillRect(padX, isSq ? 206 : 216, innerW, 2);
    ctx.restore();

    const bodyTop = isSq ? 230 : 244;
    const bodyBot = footY - 46;
    const bodyH = bodyBot - bodyTop;

    // -----------------------------------------------------------------------
    // SLIDE 1: DAFTAR RUTE / ARMADA
    // -----------------------------------------------------------------------
    if (idx === 1) {
      const rows = String(cr.s2Rows || '').split(/\r?\n/).map((r) => r.trim()).filter(Boolean).slice(0, 6);
      const rGap = 14;
      const rowH = Math.min(132, Math.floor((bodyH - rGap * Math.max(0, rows.length - 1)) / Math.max(1, rows.length)));
      rows.forEach((line, rIdx) => {
        const parts = line.split('|').map((s) => s.trim());
        const cLeft = parts[0] || '';
        const cMid = parts[1] || '';
        const cRight = parts[2] || '';
        const ry = bodyTop + rIdx * (rowH + rGap);

        ctx.save();
        ctx.fillStyle = isDark ? '#121E34' : '#ffffff';
        roundRectPath(ctx, padX, ry, innerW, rowH, 18);
        ctx.fill();
        ctx.strokeStyle = isDark ? 'rgba(253,230,138,0.24)' : `rgba(${rgb.r},${rgb.g},${rgb.b},0.18)`;
        ctx.lineWidth = 1.5;
        ctx.stroke();

        ctx.fillStyle = isDark ? '#fde68a' : brandHex;
        roundRectPath(ctx, padX, ry, 8, rowH, 4);
        ctx.fill();

        ctx.textAlign = 'left';
        ctx.textBaseline = 'middle';
        ctx.fillStyle = isDark ? '#ffffff' : '#0f172a';
        ctx.font = '800 25px "Plus Jakarta Sans", sans-serif';
        ctx.fillText(cLeft, padX + 32, ry + (cRight ? Math.round(rowH * 0.37) : Math.round(rowH / 2)), innerW * 0.58);

        if (cRight) {
          ctx.fillStyle = isDark ? '#94a3b8' : '#64748b';
          ctx.font = '600 18px "Plus Jakarta Sans", sans-serif';
          ctx.fillText(cRight, padX + 32, ry + Math.round(rowH * 0.68), innerW * 0.58);
        }

        if (cMid) {
          ctx.font = '900 24px "Montserrat", sans-serif';
          const mw = Math.min(280, Math.max(150, ctx.measureText(cMid).width + 40));
          const mh = 48;
          ctx.fillStyle = isDark ? 'rgba(253,230,138,0.16)' : (isBold ? brandHex : `rgba(${rgb.r},${rgb.g},${rgb.b},0.10)`);
          roundRectPath(ctx, padX + innerW - 24 - mw, ry + (rowH - mh) / 2, mw, mh, 12);
          ctx.fill();
          ctx.fillStyle = isDark ? '#fde68a' : (isBold ? '#ffffff' : brandHex);
          ctx.textAlign = 'center';
          ctx.fillText(cMid, padX + innerW - 24 - mw / 2, ry + rowH / 2 + 1, mw - 20);
        }
        ctx.restore();
      });
    }

    // -----------------------------------------------------------------------
    // SLIDE 2: 4 KEUNGGULAN / FASILITAS (2x2 GRID)
    // -----------------------------------------------------------------------
    if (idx === 2) {
      const items = String(cr.s3Items || '').split(/\r?\n/).map((r) => r.trim()).filter(Boolean).slice(0, 4);
      const gGap = 20;
      const boxW = (innerW - gGap) / 2;
      const boxH = (bodyH - gGap) / 2;

      for (let i = 0; i < 4; i++) {
        const parts = (items[i] || `Keunggulan ${i + 1} | Pelayanan terbaik & terpercaya`).split('|').map((s) => s.trim());
        const fTitle = parts[0] || `Keunggulan ${i + 1}`;
        const fDesc = parts[1] || '';
        const col = i % 2;
        const row = Math.floor(i / 2);
        const bx = padX + col * (boxW + gGap);
        const by = bodyTop + row * (boxH + gGap);

        ctx.save();
        ctx.fillStyle = isDark ? '#121E34' : '#ffffff';
        roundRectPath(ctx, bx, by, boxW, boxH, 22);
        ctx.fill();
        ctx.strokeStyle = isDark ? 'rgba(253,230,138,0.24)' : `rgba(${rgb.r},${rgb.g},${rgb.b},0.16)`;
        ctx.lineWidth = 1.5;
        ctx.stroke();

        // Number Badge
        ctx.fillStyle = isDark ? '#fde68a' : brandHex;
        roundRectPath(ctx, bx + 28, by + 28, 52, 52, 14);
        ctx.fill();
        ctx.fillStyle = isDark ? '#0f172a' : '#ffffff';
        ctx.font = '900 24px "Montserrat", sans-serif';
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.fillText(`0${i + 1}`, bx + 54, by + 55);

        ctx.textAlign = 'left';
        ctx.textBaseline = 'top';
        ctx.fillStyle = isDark ? '#ffffff' : '#0f172a';
        ctx.font = `800 ${isSq ? 24 : 26}px "Plus Jakarta Sans", sans-serif`;
        const tLines = wrapTextLines(ctx, fTitle, boxW - 56, 2);
        let ty = by + 98;
        tLines.forEach((ln) => {
          ctx.fillText(ln, bx + 28, ty, boxW - 56);
          ty += isSq ? 30 : 34;
        });

        ctx.fillStyle = isDark ? '#cbd5e1' : '#475569';
        ctx.font = `500 ${isSq ? 18 : 20}px "Plus Jakarta Sans", sans-serif`;
        const dLines = wrapTextLines(ctx, fDesc, boxW - 56, 4);
        let dy = ty + 12;
        dLines.forEach((ln) => {
          ctx.fillText(ln, bx + 28, dy, boxW - 56);
          dy += isSq ? 26 : 30;
        });
        ctx.restore();
      }
    }

    // -----------------------------------------------------------------------
    // SLIDE 3: TESTIMONI + CTA BOOKING BESAR
    // -----------------------------------------------------------------------
    if (idx === 3) {
      const qCardH = Math.round(bodyH * 0.48);
      ctx.save();
      ctx.fillStyle = isDark ? '#121E34' : '#ffffff';
      roundRectPath(ctx, padX, bodyTop, innerW, qCardH, 24);
      ctx.fill();
      ctx.strokeStyle = isDark ? 'rgba(253,230,138,0.28)' : `rgba(${rgb.r},${rgb.g},${rgb.b},0.18)`;
      ctx.lineWidth = 1.5;
      ctx.stroke();

      ctx.fillStyle = '#f59e0b';
      ctx.font = '800 32px "Segoe UI", sans-serif';
      ctx.textAlign = 'left';
      ctx.textBaseline = 'top';
      ctx.fillText('★★★★★', padX + 38, bodyTop + 32);

      ctx.fillStyle = isDark ? '#f8fafc' : '#0f172a';
      ctx.font = `italic 700 ${isSq ? 29 : 34}px "Cormorant Garamond", Georgia, serif`;
      const qLines = wrapTextLines(ctx, cr.s4Quote || '', innerW - 76, 4);
      let qy = bodyTop + 82;
      qLines.forEach((ln) => {
        ctx.fillText(ln, padX + 38, qy, innerW - 76);
        qy += isSq ? 38 : 44;
      });

      ctx.fillStyle = isDark ? '#fde68a' : brandHex;
      ctx.font = '800 20px "Plus Jakarta Sans", sans-serif';
      ctx.fillText('— ' + String(cr.s4Author || 'Pelanggan Kami'), padX + 38, bodyTop + qCardH - 52, innerW - 76);

      // Big CTA Box
      const ctaY = bodyTop + qCardH + 24;
      const ctaH = bodyBot - ctaY;
      const cGrad = ctx.createLinearGradient(padX, ctaY, padX + innerW, ctaY + ctaH);
      cGrad.addColorStop(0, shadeHex(brandHex, -10));
      cGrad.addColorStop(1, brandHex);
      ctx.fillStyle = cGrad;
      roundRectPath(ctx, padX, ctaY, innerW, ctaH, 24);
      ctx.fill();

      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      ctx.fillStyle = '#fde68a';
      ctx.font = '800 18px "Plus Jakarta Sans", sans-serif';
      ctx.fillText('SIAP BERANGKAT BERSAMA KAMI?', W / 2, ctaY + Math.round(ctaH * 0.25));

      ctx.fillStyle = '#ffffff';
      ctx.font = `900 ${isSq ? 34 : 40}px "Montserrat", "Plus Jakarta Sans", sans-serif`;
      ctx.fillText(String(cr.s4Cta || 'BOOKING • WA ' + waNum), W / 2, ctaY + Math.round(ctaH * 0.52), innerW - 60);

      ctx.fillStyle = 'rgba(255,255,255,0.88)';
      ctx.font = '600 19px "Plus Jakarta Sans", sans-serif';
      ctx.fillText(String(cr.s4Note || brandWebsite), W / 2, ctaY + Math.round(ctaH * 0.77), innerW - 60);
      ctx.restore();
    }

    // Slide Indicator Dots + Footer Bar
    drawCarouselDots(W, footY - 22, idx, isDark);
    drawFooterBrandBar(W, footY, footH, brandHex, brandNameFull, 'Simpan & Bagikan Post Ini', '@' + brandHandle);
  }

  // =========================================================================
  // SMART AUTO-CAPTION PER VERTIKAL (TRAVEL / PO BUS / WISATA)
  // =========================================================================
  function detectVertical() {
    if (state.captionVertical && state.captionVertical !== 'auto') {
      return state.captionVertical;
    }
    let blob = '';
    if (state.mode === 'twibbon') {
      const presetCat = TWIBBON_PRESETS[state.twPreset]?.cat;
      blob = `${state.tw.scriptTop} ${state.tw.headline} ${state.tw.metaText} ${state.tw.subCaption}`.toLowerCase();
      if (/bus|jetbus|pariwisata|ziarah|study tour|59 seat|31 seat|empty leg/.test(blob)) return 'bus';
      if (/travel|door to door|antar kota|carter|hiace|bandung|jogja|kursi/.test(blob)) return 'travel';
      if (/open trip|private trip|pulau|wisata|island|bromo|dieng/.test(blob)) return 'wisata';
      if (presetCat && presetCat !== 'ops') return presetCat;
    } else if (state.mode === 'rekap') {
      blob = `${state.rk.eyebrow} ${state.rk.tripSub} ${state.rk.locationTag} ${state.rk.specChips} ${state.rk.footerSub}`.toLowerCase();
      if (/bus|jetbus|pariwisata|armada|seat/.test(blob)) return 'bus';
      if (/travel|door to door|penumpang|hiace|elf/.test(blob)) return 'travel';
      if (/open|private trip|pulau|wisata/.test(blob)) return 'wisata';
    } else if (state.mode === 'carousel') {
      blob = `${state.cr.badge} ${state.cr.hookTitle} ${state.cr.hookSub} ${state.cr.s2Rows}`.toLowerCase();
      if (/bus|jetbus|pariwisata|ziarah|study tour|59 seat|31 seat/.test(blob)) return 'bus';
      if (/travel|door to door|antar kota|hiace|bandung|jogja/.test(blob)) return 'travel';
      if (/open|private trip|pulau|wisata/.test(blob)) return 'wisata';
    } else {
      blob = `${state.sc.badge} ${state.sc.title} ${state.sc.duration} ${state.sc.rowsText} ${state.sc.facilities}`.toLowerCase();
      if (/bus|jetbus|pariwisata|ziarah|study tour|mercedes|hino|big bus|medium bus|empty leg/.test(blob)) return 'bus';
      if (/travel|door to door|rute|jadwal\/hari|jakarta|bandung|yogyakarta|carter/.test(blob)) return 'travel';
      if (/open trip|private trip|pulau|wisata|snorkeling/.test(blob)) return 'wisata';
    }
    return DEFAULT_VERTICAL;
  }

  function buildHashtags(vertical, textBlob) {
    const hTag = '#' + brandHandle.replace(/[^a-z0-9]/gi, '');
    if (vertical === 'bus') {
      return `#sewabuspariwisata #pobus #buspariwisata #bigbus #mediumbus #studytour #buspariwisatamurah ${hTag}`;
    }
    if (vertical === 'travel') {
      return `#traveldoortodoor #travelantarkota #travelharian #carterdrop #travelhiace #travelindonesia ${hTag}`;
    }
    const lower = String(textBlob || '').toLowerCase();
    if (lower.includes('pulau pari')) {
      return `#pulaupari #kepulauanseribu #opentrippulaupari #privatetrip #wisatapulau ${hTag}`;
    }
    return `#opentrip #privatetrip #paketwisata #wisataindonesia #liburanseru ${hTag}`;
  }

  function buildAutoCaption() {
    const vertical = detectVertical();
    const handle = '@' + brandHandle;

    if (state.mode === 'twibbon') {
      const tw = state.tw;
      const head = String(tw.headline || '').replace(/\s+/g, ' ').trim();
      const ctaLine = vertical === 'bus'
        ? `Cek unit & penawaran harga sewa bus 👉 WhatsApp: ${waNum}`
        : (vertical === 'travel'
          ? `Booking kursi / carter 24 jam 👉 WhatsApp: ${waNum}`
          : `Booking & tanya jadwal langsung WhatsApp: ${waNum}`);
      const priceLabel = tw.strikePrice
        ? `💰 ~~${tw.strikePrice}~~ ➝ *${tw.priceText} ${tw.priceUnit || ''}*`.trim()
        : (tw.priceText ? `💰 ${tw.priceText} ${tw.priceUnit || ''}`.trim() : '');
      const lines = [
        `✨ ${tw.scriptTop || 'Layanan Terbaik'} — ${head}`,
        tw.metaText ? `🚐 ${tw.metaText}` : '',
        priceLabel,
        tw.subCaption ? `✅ ${tw.subCaption}` : '',
        '',
        ctaLine,
        `🌐 ${brandWebsite} | ${handle}`,
        '',
        buildHashtags(vertical, `${head} ${tw.subCaption}`),
      ];
      return lines.filter((l, i, arr) => l !== '' || (arr[i - 1] !== '' && i < arr.length - 1)).join('\n');
    }

    if (state.mode === 'rekap') {
      const rk = state.rk;
      let opener = `🎉 Terima kasih ${rk.bigNum} ${rk.unitWord} yang sudah mempercayakan perjalanan bersama ${brandNameFull}!`;
      if (rk.layout === 'opsi_c') {
        opener = `🚌 Ready Armada Pilihan: ${rk.tripSub} (${rk.bigNum} ${rk.unitWord}) — ${rk.locationTag}!`;
      } else if (rk.layout === 'opsi_e') {
        opener = `⭐ Kata Pelanggan ${brandNameFull}: ${rk.quote}`;
      }
      return [
        opener,
        rk.layout === 'opsi_c'
          ? `✅ Spesifikasi: ${String(rk.specChips || '').replace(/\s*\|\s*/g, ' • ')}`
          : `📸 ${rk.tripSub} (${rk.weekBadge}) — ${rk.locationTag}`,
        '',
        `${rk.footerCta || 'Yuk jadwalkan perjalananmu bersama kami!'}`,
        `Info & pemesanan 👉 WA ${waNum} | 🌐 ${brandWebsite}`,
        '',
        buildHashtags(vertical, `${rk.tripSub} ${rk.locationTag}`),
      ].join('\n');
    }

    if (state.mode === 'carousel') {
      const cr = state.cr;
      const hook = String(cr.hookTitle || '').replace(/\s+/g, ' ').trim();
      const rows = String(cr.s2Rows || '').split(/\r?\n/).filter(Boolean).slice(0, 6).map((r) => '• ' + r);
      return [
        `📌 ${hook}`,
        cr.hookSub || '',
        '',
        `📋 ${cr.s2Title}:`,
        ...rows,
        '',
        `👉 ${cr.s4Cta || ('Info & Booking WA ' + waNum)} | 🌐 ${brandWebsite}`,
        '',
        buildHashtags(vertical, `${hook} ${cr.s2Rows}`),
      ].filter((l, i, arr) => l !== '' || (arr[i - 1] !== '' && i < arr.length - 1)).join('\n');
    }

    const sc = state.sc;
    const rows = String(sc.rowsText || '').split(/\r?\n/).filter(Boolean).slice(0, 8).map((r) => '• ' + r);
    const isVibrant = VIBRANT_THEMES.includes(sc.theme);
    const emoji = vertical === 'bus' ? '🚌' : (vertical === 'travel' ? '🚐' : '🌴');
    const footerPrompt = vertical === 'bus'
      ? `Amankan unit tanggal pilihanmu 👉 WA ${waNum} | 🌐 ${brandWebsite}`
      : (vertical === 'travel'
        ? `Pesan kursi door to door sekarang 👉 WA ${waNum} | 🌐 ${brandWebsite}`
        : `Amankan seat sekarang 👉 WA ${waNum} | 🌐 ${brandWebsite}`);
    const dualLines = isVibrant
      ? [
          sc.seasonalBanner ? `🔥 ${sc.seasonalBanner}` : '',
          `💰 ${sc.opt1Title || 'Opsi 1'}${sc.opt1Sub ? ' (' + sc.opt1Sub + ')' : ''}: *${sc.opt1Price || '-'}*`,
          `⚡ ${sc.opt2Title || 'Opsi 2'}${sc.opt2Sub ? ' (' + sc.opt2Sub + ')' : ''}: *${sc.opt2Price || '-'}*`,
        ].filter(Boolean)
      : [sc.priceLine ? `💰 ${sc.strikePrice ? sc.strikePrice + ' ➝ ' : ''}${sc.priceLine}` : ''].filter(Boolean);

    return [
      `${emoji} ${sc.badge || 'INFO LAYANAN'} — ${sc.title} (${sc.duration})`,
      ...dualLines,
      ...rows,
      `📍 ${sc.metaLabel1 || 'Info'}: ${String(sc.meetingPoint || '').replace(/\s*\|\s*/g, ' • ')}`,
      `✅ ${sc.metaLabel2 || 'Fasilitas'}: ${sc.facilities}`,
      '',
      footerPrompt,
      '',
      buildHashtags(vertical, `${sc.title} ${sc.rowsText} ${sc.facilities}`),
    ].filter(Boolean).join('\n');
  }

  function updateAutoCaption(force = false) {
    const box = document.getElementById('csCaptionBox');
    if (!box || (captionDirty && !force)) return;
    box.value = buildAutoCaption();
  }

  // =========================================================================
  // RENDER ORCHESTRATOR
  // =========================================================================
  function render() {
    saveState();
    const resBadge = document.getElementById('csResolutionBadge');
    const rkSizeEl = document.getElementById('rkDlSizeLabel');
    const scSizeEl = document.getElementById('scDlSizeLabel');
    const crSizeEl = document.getElementById('crDlSizeLabel');
    const toggle = (id, show) => document.getElementById(id)?.classList.toggle('d-none', !show);

    if (state.mode === 'twibbon') {
      renderTwibbon({ transparentOnly: false, previewBgFill: false, exporting: false });
      if (resBadge) resBadge.textContent = '1080 × 1920 px (9:16 Reels / TikTok)';
    } else if (state.mode === 'rekap') {
      const lay = state.rk.layout;
      if (lay === 'opsi_b') renderRekapOpsiB();
      else if (lay === 'opsi_c') renderRekapOpsiC();
      else if (lay === 'opsi_d') renderRekapOpsiD();
      else if (lay === 'opsi_e') renderRekapOpsiE();
      else renderRekapOpsiA();

      const sz = state.rk.ratio === '1:1' ? '1080 × 1080 px (1:1 Square)' : '1080 × 1350 px (4:5 Feed IG)';
      if (resBadge) resBadge.textContent = sz;
      if (rkSizeEl) rkSizeEl.textContent = state.rk.ratio === '1:1' ? '1080×1080' : '1080×1350';
    } else if (state.mode === 'carousel') {
      renderCarouselSlide(state.cr.slideIdx || 0);
      const isSq = state.cr.ratio === '1:1';
      if (resBadge) resBadge.textContent = `Slide ${(state.cr.slideIdx || 0) + 1}/4 • ${isSq ? '1080×1080' : '1080×1350'}`;
      if (crSizeEl) crSizeEl.textContent = isSq ? '1080×1080' : '1080×1350';
    } else {
      renderSchedulePoster({ exporting: false });
      const mapBadge = {
        '4:5': '1080 × 1350 px (4:5 Feed IG)',
        '1:1': '1080 × 1080 px (1:1 Square)',
        '9:16': '1080 × 1920 px (9:16 Story / WA)',
      };
      const mapBtn = { '4:5': '1080×1350', '1:1': '1080×1080', '9:16': '1080×1920' };
      const rKey = state.sc.ratio || '4:5';
      if (resBadge) resBadge.textContent = mapBadge[rKey] || mapBadge['4:5'];
      if (scSizeEl) scSizeEl.textContent = mapBtn[rKey] || '1080×1350';
    }

    toggle('csTwibbonControls', state.mode === 'twibbon');
    toggle('csRekapControls', state.mode === 'rekap');
    toggle('csScheduleControls', state.mode === 'schedule');
    toggle('csCarouselControls', state.mode === 'carousel');
    toggle('csCarouselNav', state.mode === 'carousel');
    toggle('csExportTwibbonWrap', state.mode === 'twibbon');
    toggle('csExportRekapWrap', state.mode === 'rekap');
    toggle('csExportScheduleWrap', state.mode === 'schedule');
    toggle('csExportCarouselWrap', state.mode === 'carousel');

    // Photo slot availability hints per Rekap layout
    const lay = state.rk.layout;
    for (let i = 1; i <= 4; i++) {
      const card = document.getElementById(`csSlotCard${i}`);
      if (!card) continue;
      let dim = false;
      if (state.mode === 'rekap') {
        if (lay === 'opsi_b' || lay === 'opsi_d') dim = i === 4;
        else if (lay === 'opsi_c') dim = i >= 3;
        else if (lay === 'opsi_e') dim = i >= 1;
      }
      card.classList.toggle('opacity-50', dim);
    }

    updateAutoCaption(false);
  }

  // =========================================================================
  // UI BINDING & FILTERING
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

  function applyTwibbonCategoryFilter(cat) {
    state.twCatFilter = cat || 'all';
    document.querySelectorAll('[data-tw-cat]').forEach((b) => {
      b.classList.toggle('active', b.getAttribute('data-tw-cat') === state.twCatFilter);
    });
    document.querySelectorAll('[data-tw-preset]').forEach((btn) => {
      const bCat = btn.getAttribute('data-cat') || 'wisata';
      const show = state.twCatFilter === 'all' || bCat === state.twCatFilter;
      btn.classList.toggle('d-none', !show);
    });
  }

  function applyScheduleSourceTab(src) {
    state.sc.sourceTab = ['travel', 'fleet', 'tour'].includes(src) ? src : 'travel';
    document.querySelectorAll('[data-sc-source]').forEach((b) => {
      b.classList.toggle('active', b.getAttribute('data-sc-source') === state.sc.sourceTab);
    });
    document.getElementById('scSrcTravel')?.classList.toggle('d-none', state.sc.sourceTab !== 'travel');
    document.getElementById('scSrcFleet')?.classList.toggle('d-none', state.sc.sourceTab !== 'fleet');
    document.getElementById('scSrcTour')?.classList.toggle('d-none', state.sc.sourceTab !== 'tour');
  }

  function syncFormInputs() {
    const map = [
      ['twScrimTheme', state.tw, 'scrimTheme'],
      ['twFrameStyle', state.tw, 'frameStyle'],
      ['twHeadlineFont', state.tw, 'headlineFont'],
      ['twTextScale', state.tw, 'textScale'],
      ['twAccentColor', state.tw, 'accentColor'],
      ['twPosition', state.tw, 'position'],
      ['twLogoMode', state.tw, 'logoMode'],
      ['twWatermark', state.tw, 'watermark'],
      ['twScriptTop', state.tw, 'scriptTop'],
      ['twHeadline', state.tw, 'headline'],
      ['twSubMode', state.tw, 'subMode'],
      ['twMetaText', state.tw, 'metaText'],
      ['twStrikePrice', state.tw, 'strikePrice'],
      ['twPriceText', state.tw, 'priceText'],
      ['twPriceUnit', state.tw, 'priceUnit'],
      ['twPromoStamp', state.tw, 'promoStamp'],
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
      ['rkSpecChips', state.rk, 'specChips'],
      ['rkQuote', state.rk, 'quote'],
      ['rkQuoteAuthor', state.rk, 'quoteAuthor'],
      ['rkFooterName', state.rk, 'footerName'],
      ['rkFooterSub', state.rk, 'footerSub'],
      ['rkFooterCta', state.rk, 'footerCta'],
      ['rkFooterSocial', state.rk, 'footerSocial'],
      ['rkBrandColor', state.rk, 'brandColor'],
      ['scBadge', state.sc, 'badge'],
      ['scScriptTop', state.sc, 'scriptTop'],
      ['scDuration', state.sc, 'duration'],
      ['scTitle', state.sc, 'title'],
      ['scStrikePrice', state.sc, 'strikePrice'],
      ['scPriceLine', state.sc, 'priceLine'],
      ['scPromoStamp', state.sc, 'promoStamp'],
      ['scOpt1Title', state.sc, 'opt1Title'],
      ['scOpt1Sub', state.sc, 'opt1Sub'],
      ['scOpt1Price', state.sc, 'opt1Price'],
      ['scOpt2Title', state.sc, 'opt2Title'],
      ['scOpt2Sub', state.sc, 'opt2Sub'],
      ['scOpt2Price', state.sc, 'opt2Price'],
      ['scSeasonalBanner', state.sc, 'seasonalBanner'],
      ['scSocialIg', state.sc, 'socialIg'],
      ['scSocialTiktok', state.sc, 'socialTiktok'],
      ['scCardHeading', state.sc, 'cardHeading'],
      ['scRows', state.sc, 'rowsText'],
      ['scMetaLabel1', state.sc, 'metaLabel1'],
      ['scMeetingPoint', state.sc, 'meetingPoint'],
      ['scMetaLabel2', state.sc, 'metaLabel2'],
      ['scFacilities', state.sc, 'facilities'],
      ['scFooterCta', state.sc, 'footerCta'],
      ['scFooterSocial', state.sc, 'footerSocial'],
      ['scBrandColor', state.sc, 'brandColor'],
      ['scFocusY', state.sc, 'focusY'],
      ['crBadge', state.cr, 'badge'],
      ['crSwipeText', state.cr, 'swipeText'],
      ['crHookTitle', state.cr, 'hookTitle'],
      ['crHookSub', state.cr, 'hookSub'],
      ['crFocusY', state.cr, 'focusY'],
      ['crS2Title', state.cr, 's2Title'],
      ['crS2Sub', state.cr, 's2Sub'],
      ['crS2Rows', state.cr, 's2Rows'],
      ['crS3Title', state.cr, 's3Title'],
      ['crS3Sub', state.cr, 's3Sub'],
      ['crS3Items', state.cr, 's3Items'],
      ['crS4Title', state.cr, 's4Title'],
      ['crS4Quote', state.cr, 's4Quote'],
      ['crS4Author', state.cr, 's4Author'],
      ['crS4Cta', state.cr, 's4Cta'],
      ['crS4Note', state.cr, 's4Note'],
      ['crBrandColor', state.cr, 'brandColor'],
    ];
    map.forEach(([id, obj, key]) => {
      const el = document.getElementById(id);
      if (el) el.value = obj[key] ?? '';
    });

    const botChk = document.getElementById('twHasBotScrim');
    if (botChk) botChk.checked = Boolean(state.tw.hasBotScrim);
    const twSzChk = document.getElementById('twSafeZone');
    if (twSzChk) twSzChk.checked = Boolean(state.tw.showSafeZone);
    const scSzChk = document.getElementById('scSafeZone');
    if (scSzChk) scSzChk.checked = Boolean(state.sc.showSafeZone);

    const capSel = document.getElementById('csCaptionVertical');
    if (capSel) capSel.value = state.captionVertical || 'auto';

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
    document.querySelectorAll('[data-rk-ratio]').forEach((b) => {
      b.classList.toggle('active', b.getAttribute('data-rk-ratio') === (state.rk.ratio || '4:5'));
    });
    document.querySelectorAll('[data-sc-theme]').forEach((b) => {
      b.classList.toggle('active', b.getAttribute('data-sc-theme') === (state.sc.theme || 'clean_light'));
    });
    document.querySelectorAll('[data-sc-ratio]').forEach((b) => {
      b.classList.toggle('active', b.getAttribute('data-sc-ratio') === (state.sc.ratio || '4:5'));
    });
    document.querySelectorAll('[data-cr-theme]').forEach((b) => {
      b.classList.toggle('active', b.getAttribute('data-cr-theme') === (state.cr.theme || 'editorial_light'));
    });
    document.querySelectorAll('[data-cr-ratio]').forEach((b) => {
      b.classList.toggle('active', b.getAttribute('data-cr-ratio') === (state.cr.ratio || '4:5'));
    });
    const crIdx = Number(state.cr.slideIdx || 0);
    document.querySelectorAll('[data-cr-slide]').forEach((b) => {
      b.classList.toggle('active', Number(b.getAttribute('data-cr-slide')) === crIdx);
    });
    document.querySelectorAll('[data-cr-nav]').forEach((b) => {
      b.classList.toggle('active', Number(b.getAttribute('data-cr-nav')) === crIdx);
    });
    for (let i = 0; i < 4; i++) {
      document.getElementById(`crPane${i}`)?.classList.toggle('d-none', i !== crIdx);
    }

    applyTwibbonCategoryFilter(state.twCatFilter || 'all');
    applyScheduleSourceTab(state.sc.sourceTab || 'travel');

    const priceFields = document.getElementById('twPriceFields');
    if (priceFields) priceFields.classList.toggle('d-none', state.tw.subMode === 'pill');
    const twMetaLbl = document.getElementById('twMetaLabel');
    if (twMetaLbl) {
      twMetaLbl.textContent = state.tw.subMode === 'pill' ? 'Teks Pill Badge' : 'Meta / Durasi (di tengah garis)';
    }

    const lay = state.rk.layout;
    document.getElementById('rkOpsiAOnlyFields')?.classList.toggle('d-none', lay === 'opsi_b');
    document.getElementById('rkOpsiBOnlyFields')?.classList.toggle('d-none', !['opsi_b', 'opsi_d'].includes(lay));
    document.getElementById('rkSpecWrap')?.classList.toggle('d-none', lay !== 'opsi_c');
    document.getElementById('rkQuoteWrap')?.classList.toggle('d-none', lay !== 'opsi_e');
    document.getElementById('scVibrantFields')?.classList.toggle('d-none', !VIBRANT_THEMES.includes(state.sc.theme));
  }

  function wireControls() {
    document.querySelectorAll('[data-cs-mode]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const m = btn.getAttribute('data-cs-mode');
        state.mode = ['twibbon', 'rekap', 'schedule', 'carousel'].includes(m) ? m : 'twibbon';
        captionDirty = false;
        syncFormInputs();
        render();
        loadDbPresets();
        if (state.mode === 'schedule' || state.mode === 'carousel') {
          if (!toursCache.length) loadTours(false);
          if (!sourcesLoaded) loadSources();
        }
      });
    });

    document.getElementById('csCompanySelect')?.addEventListener('change', (e) => {
      const u = new URL(location.href);
      u.searchParams.set('company_id', e.target.value);
      location.href = u.toString();
    });

    // Twibbon category filter
    document.querySelectorAll('[data-tw-cat]').forEach((btn) => {
      btn.addEventListener('click', () => {
        applyTwibbonCategoryFilter(btn.getAttribute('data-tw-cat'));
        saveState();
      });
    });

    // Twibbon presets
    document.querySelectorAll('[data-tw-preset]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const key = btn.getAttribute('data-tw-preset');
        const p = TWIBBON_PRESETS[key];
        if (!p) return;
        state.twPreset = key;
        const copy = Object.assign({ strikePrice: '', promoStamp: '' }, p);
        delete copy.cat;
        Object.assign(state.tw, copy);
        captionDirty = false;
        syncFormInputs();
        render();
      });
    });

    // Quick promo stamp chips (tw & sc)
    document.querySelectorAll('[data-stamp-target]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const tgt = btn.getAttribute('data-stamp-target');
        const val = btn.getAttribute('data-stamp-val') || '';
        if (tgt === 'sc') state.sc.promoStamp = val;
        else state.tw.promoStamp = val;
        syncFormInputs();
        render();
      });
    });

    // Schedule operational & vibrant quick-fill presets
    document.querySelectorAll('[data-sc-ops]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const key = btn.getAttribute('data-sc-ops');
        const p = SCHEDULE_OPS_PRESETS[key];
        if (!p) return;
        Object.assign(state.sc, p);
        captionDirty = false;
        syncFormInputs();
        render();
      });
    });

    document.querySelectorAll('[data-sc-vibrant]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const key = btn.getAttribute('data-sc-vibrant');
        const p = SCHEDULE_VIBRANT_PRESETS[key];
        if (!p) return;
        Object.assign(state.sc, p);
        captionDirty = false;
        syncFormInputs();
        render();
      });
    });

    document.querySelectorAll('[data-seasonal-val]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.sc.seasonalBanner = btn.getAttribute('data-seasonal-val') || '';
        captionDirty = false;
        syncFormInputs();
        render();
      });
    });

    // Rekap layouts, ratios & quick copy presets
    document.querySelectorAll('[data-rk-layout]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const l = btn.getAttribute('data-rk-layout');
        state.rk.layout = ['opsi_a', 'opsi_b', 'opsi_c', 'opsi_d', 'opsi_e'].includes(l) ? l : 'opsi_a';
        captionDirty = false;
        syncFormInputs();
        render();
      });
    });

    document.querySelectorAll('[data-rk-ratio]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.rk.ratio = btn.getAttribute('data-rk-ratio') === '1:1' ? '1:1' : '4:5';
        syncFormInputs();
        render();
      });
    });

    document.querySelectorAll('[data-rk-preset]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const key = btn.getAttribute('data-rk-preset');
        const p = REKAP_PRESETS[key];
        if (!p) return;
        Object.assign(state.rk, p);
        captionDirty = false;
        syncFormInputs();
        render();
      });
    });

    // Schedule sources, themes & ratios
    document.querySelectorAll('[data-sc-source]').forEach((btn) => {
      btn.addEventListener('click', () => {
        applyScheduleSourceTab(btn.getAttribute('data-sc-source'));
        saveState();
      });
    });

    document.querySelectorAll('[data-sc-theme]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const th = btn.getAttribute('data-sc-theme');
        const validThemes = ['clean_light', 'dark_gold', 'promo_bold', 'modern_grid', ...VIBRANT_THEMES];
        state.sc.theme = validThemes.includes(th) ? th : 'clean_light';
        if (state.sc.theme === 'flyer_story') {
          state.sc.ratio = '9:16';
        }
        syncFormInputs();
        render();
      });
    });

    document.querySelectorAll('[data-sc-ratio]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const r = btn.getAttribute('data-sc-ratio');
        state.sc.ratio = ['4:5', '1:1', '9:16'].includes(r) ? r : '4:5';
        syncFormInputs();
        render();
      });
    });

    // Form bindings
    bindVal('twFrameStyle', state.tw, 'frameStyle', 'change');
    bindVal('twScrimTheme', state.tw, 'scrimTheme', 'change');
    bindVal('twHeadlineFont', state.tw, 'headlineFont', 'change');
    bindVal('twTextScale', state.tw, 'textScale');
    bindVal('twAccentColor', state.tw, 'accentColor');
    bindVal('twPosition', state.tw, 'position', 'change');
    bindVal('twLogoMode', state.tw, 'logoMode', 'change');
    bindVal('twWatermark', state.tw, 'watermark');
    bindVal('twScriptTop', state.tw, 'scriptTop');
    bindVal('twHeadline', state.tw, 'headline');
    bindVal('twMetaText', state.tw, 'metaText');
    bindVal('twStrikePrice', state.tw, 'strikePrice');
    bindVal('twPriceText', state.tw, 'priceText');
    bindVal('twPriceUnit', state.tw, 'priceUnit');
    bindVal('twPromoStamp', state.tw, 'promoStamp');
    bindVal('twSubCaption', state.tw, 'subCaption');
    bindVal('twBotTag', state.tw, 'botTag');
    bindVal('twPillColor', state.tw, 'pillColor');
    bindVal('twFocusY', state.tw, 'focusY');
    bindVal('twZoom', state.tw, 'zoom');

    document.getElementById('twSubMode')?.addEventListener('change', (e) => {
      state.tw.subMode = e.target.value === 'pill' ? 'pill' : 'price';
      syncFormInputs();
      render();
    });
    document.getElementById('twHasBotScrim')?.addEventListener('change', (e) => {
      state.tw.hasBotScrim = e.target.checked;
      render();
    });
    document.getElementById('twSafeZone')?.addEventListener('change', (e) => {
      state.tw.showSafeZone = e.target.checked;
      render();
    });
    document.getElementById('scSafeZone')?.addEventListener('change', (e) => {
      state.sc.showSafeZone = e.target.checked;
      render();
    });

    bindVal('rkBigNum', state.rk, 'bigNum');
    bindVal('rkUnitWord', state.rk, 'unitWord');
    bindVal('rkWeekBadge', state.rk, 'weekBadge');
    bindVal('rkEyebrow', state.rk, 'eyebrow');
    bindVal('rkTripSub', state.rk, 'tripSub');
    bindVal('rkLocationTag', state.rk, 'locationTag');
    bindVal('rkSpecChips', state.rk, 'specChips');
    bindVal('rkQuote', state.rk, 'quote');
    bindVal('rkQuoteAuthor', state.rk, 'quoteAuthor');
    bindVal('rkFooterName', state.rk, 'footerName');
    bindVal('rkFooterSub', state.rk, 'footerSub');
    bindVal('rkFooterCta', state.rk, 'footerCta');
    bindVal('rkFooterSocial', state.rk, 'footerSocial');
    bindVal('rkBrandColor', state.rk, 'brandColor');

    bindVal('scBadge', state.sc, 'badge');
    bindVal('scScriptTop', state.sc, 'scriptTop');
    bindVal('scDuration', state.sc, 'duration');
    bindVal('scTitle', state.sc, 'title');
    bindVal('scStrikePrice', state.sc, 'strikePrice');
    bindVal('scPriceLine', state.sc, 'priceLine');
    bindVal('scPromoStamp', state.sc, 'promoStamp');
    bindVal('scOpt1Title', state.sc, 'opt1Title');
    bindVal('scOpt1Sub', state.sc, 'opt1Sub');
    bindVal('scOpt1Price', state.sc, 'opt1Price');
    bindVal('scOpt2Title', state.sc, 'opt2Title');
    bindVal('scOpt2Sub', state.sc, 'opt2Sub');
    bindVal('scOpt2Price', state.sc, 'opt2Price');
    bindVal('scSeasonalBanner', state.sc, 'seasonalBanner');
    bindVal('scSocialIg', state.sc, 'socialIg');
    bindVal('scSocialTiktok', state.sc, 'socialTiktok');
    bindVal('scCardHeading', state.sc, 'cardHeading');
    bindVal('scRows', state.sc, 'rowsText');
    bindVal('scMetaLabel1', state.sc, 'metaLabel1');
    bindVal('scMeetingPoint', state.sc, 'meetingPoint');
    bindVal('scMetaLabel2', state.sc, 'metaLabel2');
    bindVal('scFacilities', state.sc, 'facilities');
    bindVal('scFooterCta', state.sc, 'footerCta');
    bindVal('scFooterSocial', state.sc, 'footerSocial');
    bindVal('scBrandColor', state.sc, 'brandColor');
    bindVal('scFocusY', state.sc, 'focusY');

    // Carousel bindings & controls
    bindVal('crBadge', state.cr, 'badge');
    bindVal('crSwipeText', state.cr, 'swipeText');
    bindVal('crHookTitle', state.cr, 'hookTitle');
    bindVal('crHookSub', state.cr, 'hookSub');
    bindVal('crFocusY', state.cr, 'focusY');
    bindVal('crS2Title', state.cr, 's2Title');
    bindVal('crS2Sub', state.cr, 's2Sub');
    bindVal('crS2Rows', state.cr, 's2Rows');
    bindVal('crS3Title', state.cr, 's3Title');
    bindVal('crS3Sub', state.cr, 's3Sub');
    bindVal('crS3Items', state.cr, 's3Items');
    bindVal('crS4Title', state.cr, 's4Title');
    bindVal('crS4Quote', state.cr, 's4Quote');
    bindVal('crS4Author', state.cr, 's4Author');
    bindVal('crS4Cta', state.cr, 's4Cta');
    bindVal('crS4Note', state.cr, 's4Note');
    bindVal('crBrandColor', state.cr, 'brandColor');

    document.querySelectorAll('[data-cr-theme]').forEach((b) => {
      b.addEventListener('click', () => {
        state.cr.theme = b.getAttribute('data-cr-theme') || 'editorial_light';
        syncFormInputs();
        render();
      });
    });
    document.querySelectorAll('[data-cr-ratio]').forEach((b) => {
      b.addEventListener('click', () => {
        state.cr.ratio = b.getAttribute('data-cr-ratio') === '1:1' ? '1:1' : '4:5';
        syncFormInputs();
        render();
      });
    });
    document.querySelectorAll('[data-cr-preset]').forEach((b) => {
      b.addEventListener('click', () => {
        const p = CAROUSEL_PRESETS[b.getAttribute('data-cr-preset')];
        if (!p) return;
        Object.assign(state.cr, p);
        captionDirty = false;
        syncFormInputs();
        render();
      });
    });
    const setCrSlide = (n) => {
      state.cr.slideIdx = (Number(n) + 4) % 4;
      syncFormInputs();
      render();
    };
    document.querySelectorAll('[data-cr-slide], [data-cr-nav]').forEach((b) => {
      b.addEventListener('click', () => {
        const idx = b.hasAttribute('data-cr-slide') ? b.getAttribute('data-cr-slide') : b.getAttribute('data-cr-nav');
        setCrSlide(Number(idx || 0));
      });
    });
    document.getElementById('btnCrPrev')?.addEventListener('click', () => setCrSlide((state.cr.slideIdx || 0) - 1));
    document.getElementById('btnCrNext')?.addEventListener('click', () => setCrSlide((state.cr.slideIdx || 0) + 1));

    const crCoverInp = document.getElementById('crCoverFile');
    crCoverInp?.addEventListener('change', async () => {
      const file = crCoverInp.files && crCoverInp.files[0];
      if (!file) return;
      try {
        const { img } = await readImageFile(file);
        crCoverImg = img;
        document.getElementById('crCoverClearBtn')?.classList.remove('d-none');
        render();
      } catch (err) {
        alert(err.message || 'Gagal membaca gambar.');
      }
    });
    document.getElementById('crCoverClearBtn')?.addEventListener('click', () => {
      crCoverImg = null;
      if (crCoverInp) crCoverInp.value = '';
      document.getElementById('crCoverClearBtn')?.classList.add('d-none');
      render();
    });

    document.getElementById('btnCrPullTravel')?.addEventListener('click', async () => {
      if (!sourcesLoaded) await loadSources();
      const routes = travelCache.routes || [];
      const infoEl = document.getElementById('crPullInfo');
      if (!routes.length) {
        if (infoEl) { infoEl.classList.remove('d-none'); infoEl.textContent = 'Belum ada rute Travel aktif.'; }
        return;
      }
      const pick = routes.slice(0, 6);
      Object.assign(state.cr, CAROUSEL_PRESETS.travel);
      state.cr.s2Rows = pick.map((r) => `${r.name} | ${r.price_text} | ${r.times_badge}`).join('\n');
      state.cr.slideIdx = 1;
      captionDirty = false;
      syncFormInputs();
      render();
      if (infoEl) { infoEl.classList.remove('d-none'); infoEl.textContent = `Slide 2 diisi ${pick.length} rute Travel dari database.`; }
    });

    document.getElementById('btnCrPullFleet')?.addEventListener('click', async () => {
      if (!sourcesLoaded) await loadSources();
      const groups = fleetCache.groups || [];
      const infoEl = document.getElementById('crPullInfo');
      if (!groups.length) {
        if (infoEl) { infoEl.classList.remove('d-none'); infoEl.textContent = 'Belum ada armada aktif.'; }
        return;
      }
      const pick = groups.slice(0, 6);
      Object.assign(state.cr, CAROUSEL_PRESETS.bus);
      state.cr.s2Rows = pick.map((g) => `${g.short_label} | ${g.seat_label} | ${g.unit_count} Unit Ready`).join('\n');
      state.cr.slideIdx = 1;
      captionDirty = false;
      syncFormInputs();
      render();
      if (infoEl) { infoEl.classList.remove('d-none'); infoEl.textContent = `Slide 2 diisi ${pick.length} tipe armada (total ${fleetCache.total_units} unit).`; }
    });

    document.querySelectorAll('[data-brand-swatch]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const col = btn.getAttribute('data-brand-swatch');
        state.rk.brandColor = col;
        state.sc.brandColor = col;
        state.cr.brandColor = col;
        state.tw.pillColor = col;
        syncFormInputs();
        render();
      });
    });

    // Twibbon Background Photo
    const twFile = document.getElementById('twBgFile');
    twFile?.addEventListener('change', async () => {
      const file = twFile.files && twFile.files[0];
      if (!file) return;
      try {
        const { img } = await readImageFile(file);
        twBgImg = img;
        document.getElementById('twBgClearBtn')?.classList.remove('d-none');
        render();
      } catch (err) {
        alert(err.message || 'Gagal membaca gambar.');
      }
    });
    document.getElementById('twBgClearBtn')?.addEventListener('click', () => {
      twBgImg = null;
      if (twFile) twFile.value = '';
      document.getElementById('twBgClearBtn')?.classList.add('d-none');
      render();
    });

    // Rekap single & bulk photos
    for (let i = 0; i < 5; i++) {
      const inp = document.getElementById(`rkFile${i}`);
      const clearBtn = document.getElementById(`rkClear${i}`);
      const focusInp = document.getElementById(`rkFocus${i}`);
      const thumb = document.getElementById(`rkThumb${i}`);

      inp?.addEventListener('change', async () => {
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
      clearBtn?.addEventListener('click', () => {
        rkImgs[i] = null;
        if (inp) inp.value = '';
        if (thumb) thumb.innerHTML = '<i class="bi bi-image"></i>';
        clearBtn.classList.add('d-none');
        render();
      });
      focusInp?.addEventListener('input', () => {
        state.rk.focusY[i] = Number(focusInp.value);
        render();
      });
    }

    const bulkInp = document.getElementById('rkBulkFiles');
    bulkInp?.addEventListener('change', async () => {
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

    // Stats Fetch (Rekap)
    const fetchBtn = document.getElementById('btnFetchStats');
    if (fetchBtn) {
      const setPeriodPreset = (preset) => {
        const fromInp = document.getElementById('csStatsFrom');
        const toInp = document.getElementById('csStatsTo');
        if (!fromInp || !toInp) return;
        const now = new Date();
        const fmt = (d) => d.toISOString().slice(0, 10);
        if (preset === 'last_week') {
          const day = (now.getDay() + 6) % 7;
          const thisMon = new Date(now.getFullYear(), now.getMonth(), now.getDate() - day);
          const lastMon = new Date(thisMon.getFullYear(), thisMon.getMonth(), thisMon.getDate() - 7);
          const lastSun = new Date(lastMon.getFullYear(), lastMon.getMonth(), lastMon.getDate() + 6);
          fromInp.value = fmt(lastMon);
          toInp.value = fmt(lastSun);
          state.rk.weekBadge = 'MINGGU LALU';
          state.rk.eyebrow = 'REKAP PERJALANAN MINGGU LALU';
        } else if (preset === 'this_month') {
          const first = new Date(now.getFullYear(), now.getMonth(), 1);
          fromInp.value = fmt(first);
          toInp.value = fmt(now);
          state.rk.weekBadge = 'BULAN INI';
          state.rk.eyebrow = 'REKAP PERJALANAN BULAN INI';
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
          if (j.suggested_unit) state.rk.unitWord = j.suggested_unit;
          captionDirty = false;
          syncFormInputs();
          render();
          if (infoEl) {
            infoEl.classList.remove('d-none');
            infoEl.innerHTML =
              `Total: <strong>${j.total_count}</strong> ` +
              `(Wisata: ${j.tour_pax} pax, Travel: ${j.travel_pax} pnp, PO Bus/Rental: ${j.rental_cnt} ord) — diisi <strong>${j.suggested_plus} ${j.suggested_unit || ''}</strong>`;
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
      renderTwibbon({ transparentOnly: true, exporting: true });
      const url = canvas.toDataURL('image/png');
      render();
      triggerDownload(url, `twibbon-${compSlug}-${slug(state.tw.headline)}-TRANSPARAN.png`);
    });

    document.getElementById('btnDlTwibbonJpg')?.addEventListener('click', async () => {
      if (document.fonts && document.fonts.ready) await document.fonts.ready;
      renderTwibbon({ transparentOnly: false, previewBgFill: true, exporting: true });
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
      renderSchedulePoster({ exporting: true });
      const url = canvas.toDataURL('image/jpeg', 0.94);
      render();
      triggerDownload(url, `poster-${compSlug}-${slug(state.sc.title)}-${new Date().toISOString().slice(0, 10)}.jpg`);
    });

    document.getElementById('btnDlSchedulePng')?.addEventListener('click', async () => {
      if (document.fonts && document.fonts.ready) await document.fonts.ready;
      renderSchedulePoster({ exporting: true });
      const url = canvas.toDataURL('image/png');
      render();
      triggerDownload(url, `poster-${compSlug}-${slug(state.sc.title)}-${new Date().toISOString().slice(0, 10)}.png`);
    });

    document.getElementById('btnDlCarouselOne')?.addEventListener('click', async () => {
      if (document.fonts && document.fonts.ready) await document.fonts.ready;
      const curIdx = state.cr.slideIdx || 0;
      renderCarouselSlide(curIdx);
      const url = canvas.toDataURL('image/jpeg', 0.94);
      triggerDownload(url, `carousel-${compSlug}-slide-${curIdx + 1}.jpg`);
    });

    document.getElementById('btnDlCarouselAll')?.addEventListener('click', async () => {
      if (document.fonts && document.fonts.ready) await document.fonts.ready;
      const prevIdx = state.cr.slideIdx || 0;
      const stamp = new Date().toISOString().slice(0, 10);
      for (let i = 0; i < 4; i++) {
        renderCarouselSlide(i);
        const url = canvas.toDataURL('image/jpeg', 0.94);
        triggerDownload(url, `carousel-${compSlug}-${stamp}-slide-${i + 1}.jpg`);
        await new Promise((r) => setTimeout(r, 180));
      }
      renderCarouselSlide(prevIdx);
    });

    // Schedule photo upload
    const scFile = document.getElementById('scBgFile');
    scFile?.addEventListener('change', async () => {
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
    document.getElementById('scBgClearBtn')?.addEventListener('click', () => {
      scBgImg = null;
      if (scFile) scFile.value = '';
      document.getElementById('scBgClearBtn')?.classList.add('d-none');
      render();
    });

    // Data Pull Controls (Travel, Fleet/PO Bus, Tours)
    document.getElementById('btnFetchTours')?.addEventListener('click', () => loadTours(true));
    document.getElementById('scPkgSelect')?.addEventListener('change', () => applyTourSelection());
    document.getElementById('btnApplyTravelCity')?.addEventListener('click', () => applyTravelCitySelection());
    document.getElementById('scTravelSearch')?.addEventListener('input', () => renderTravelRouteOptions());
    document.getElementById('btnApplyTravelRoute')?.addEventListener('click', () => applyTravelRouteSelection());
    document.getElementById('btnApplyFleet')?.addEventListener('click', () => applyFleetSelection());

    // Caption controls
    const capBox = document.getElementById('csCaptionBox');
    capBox?.addEventListener('input', () => { captionDirty = true; });
    document.getElementById('csCaptionVertical')?.addEventListener('change', (e) => {
      state.captionVertical = e.target.value;
      captionDirty = false;
      saveState();
      updateAutoCaption(true);
    });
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

    // AI Caption Variation & WhatsApp Bridge
    document.getElementById('btnAiCaption')?.addEventListener('click', () => generateAiCaption());
    document.getElementById('btnOpenWaModal')?.addEventListener('click', () => openWaSendModal());
    document.getElementById('btnConfirmWaSend')?.addEventListener('click', () => confirmWaSend());
    document.querySelectorAll('input[name="waTargetMode"]').forEach((r) => {
      r.addEventListener('change', () => {
        const isPhone = document.getElementById('waModePhone')?.checked;
        document.getElementById('waTargetConvWrap')?.classList.toggle('d-none', Boolean(isPhone));
        document.getElementById('waTargetPhoneWrap')?.classList.toggle('d-none', !isPhone);
      });
    });

    // DB Presets & Reset
    document.getElementById('btnLoadDbPreset')?.addEventListener('click', () => applySelectedDbPreset());
    document.getElementById('btnSaveDbPreset')?.addEventListener('click', () => saveDbPreset());
    document.getElementById('btnDelDbPreset')?.addEventListener('click', () => deleteDbPreset());
    document.getElementById('btnResetStudio')?.addEventListener('click', () => {
      localStorage.removeItem(STORAGE_KEY);
      const fresh = defaultState();
      state.twPreset = fresh.twPreset;
      state.twCatFilter = fresh.twCatFilter;
      state.captionVertical = fresh.captionVertical;
      state.tw = fresh.tw;
      state.rk = fresh.rk;
      state.sc = fresh.sc;
      state.cr = fresh.cr;
      captionDirty = false;
      document.getElementById('csAiCaptionBadge')?.classList.add('d-none');
      syncFormInputs();
      render();
    });
  }

  // =========================================================================
  // AI CAPTION GENERATOR & WHATSAPP OMNICHANNEL BRIDGE
  // =========================================================================
  function buildAiSummaryText() {
    if (state.mode === 'twibbon') {
      return [
        `${state.tw.scriptTop} - ${state.tw.headline}`,
        state.tw.metaText,
        state.tw.strikePrice ? `Harga promo dari ${state.tw.strikePrice} jadi ${state.tw.priceText} ${state.tw.priceUnit}` : `${state.tw.priceText} ${state.tw.priceUnit}`,
        state.tw.subCaption,
      ].filter(Boolean).join('\n');
    }
    if (state.mode === 'rekap') {
      return [
        `${state.rk.eyebrow}: ${state.rk.bigNum} ${state.rk.unitWord}`,
        state.rk.tripSub,
        state.rk.locationTag,
        state.rk.specChips,
        state.rk.layout === 'opsi_e' ? state.rk.quote : '',
      ].filter(Boolean).join('\n');
    }
    if (state.mode === 'carousel') {
      return [
        `${state.cr.badge} - ${state.cr.hookTitle}`,
        state.cr.hookSub,
        state.cr.s2Title + ':\n' + state.cr.s2Rows,
        state.cr.s3Title + ':\n' + state.cr.s3Items,
        state.cr.s4Cta,
      ].filter(Boolean).join('\n');
    }
    return [
      `${state.sc.badge} - ${state.sc.title} (${state.sc.duration})`,
      VIBRANT_THEMES.includes(state.sc.theme)
        ? `${state.sc.opt1Title}: ${state.sc.opt1Price} | ${state.sc.opt2Title}: ${state.sc.opt2Price}`
        : (state.sc.strikePrice ? `Harga dari ${state.sc.strikePrice} menjadi ${state.sc.priceLine}` : state.sc.priceLine),
      state.sc.seasonalBanner || '',
      state.sc.rowsText,
      `${state.sc.metaLabel1}: ${state.sc.meetingPoint}`,
      `${state.sc.metaLabel2}: ${state.sc.facilities}`,
    ].filter(Boolean).join('\n');
  }

  async function generateAiCaption() {
    if (!cfg.ai_caption_url) return;
    const btn = document.getElementById('btnAiCaption');
    const badge = document.getElementById('csAiCaptionBadge');
    const box = document.getElementById('csCaptionBox');
    const tone = document.getElementById('csAiTone')?.value || 'santai';
    if (!btn || !box) return;

    const orig = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Meracik...';
    try {
      const fd = new FormData();
      fd.set('csrf_token', cfg.csrf_token || '');
      fd.set('company_id', cid);
      fd.set('tone', tone);
      fd.set('vertical', detectVertical());
      fd.set('mode', state.mode);
      fd.set('brand_name', brandNameFull);
      fd.set('brand_wa', waNum);
      fd.set('brand_website', brandWebsite);
      fd.set('brand_handle', brandHandle);
      fd.set('summary', buildAiSummaryText());

      const res = await fetch(cfg.ai_caption_url, { method: 'POST', body: fd });
      const j = await res.json();
      if (!res.ok || !j.ok) throw new Error(j.error || 'Gagal membuat variasi caption.');
      box.value = j.caption || '';
      captionDirty = true;
      if (badge) {
        badge.textContent = j.source === 'ai' ? 'AI Live' : 'Template Cerdas';
        badge.classList.remove('d-none');
      }
    } catch (err) {
      alert(err.message || 'Gagal memanggil generator caption.');
    } finally {
      btn.disabled = false;
      btn.innerHTML = orig;
    }
  }

  let waPendingDataUrl = '';
  let waPendingFilename = 'konten.jpg';

  function showWaAlert(text, kind = 'info') {
    const el = document.getElementById('waSendAlert');
    if (!el) return;
    el.textContent = text;
    el.className = `alert alert-${kind} py-2 px-3 small mb-0`;
    el.classList.remove('d-none');
  }

  async function openWaSendModal() {
    if (document.fonts && document.fonts.ready) await document.fonts.ready;

    // Render bersih tanpa safe-zone overlay (untuk twibbon isi background agar rapi di WA)
    if (state.mode === 'twibbon') {
      renderTwibbon({ transparentOnly: false, previewBgFill: true, exporting: true });
    } else if (state.mode === 'schedule') {
      renderSchedulePoster({ exporting: true });
    } else if (state.mode === 'carousel') {
      renderCarouselSlide(state.cr.slideIdx || 0);
    } else {
      render();
    }
    waPendingDataUrl = canvas.toDataURL('image/jpeg', 0.90);
    waPendingFilename = `studio-${String(cfg.company_code || 'vst').toLowerCase()}-${state.mode}.jpg`;
    render();

    const thumb = document.getElementById('waModalThumb');
    if (thumb) thumb.src = waPendingDataUrl;
    const infoEl = document.getElementById('waModalInfo');
    if (infoEl) infoEl.textContent = `${canvas.width} × ${canvas.height} px • Siap dikirim via WhatsApp Omnichannel`;

    const capBox = document.getElementById('csCaptionBox');
    const waCap = document.getElementById('waCaptionInput');
    if (waCap && capBox) waCap.value = capBox.value;

    const fb = document.getElementById('waWebFallbackBtn');
    if (fb && waCap) fb.href = 'https://wa.me/?text=' + encodeURIComponent(waCap.value);

    document.getElementById('waSendAlert')?.classList.add('d-none');

    const modalEl = document.getElementById('csWaSendModal');
    if (modalEl && window.bootstrap && window.bootstrap.Modal) {
      window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
    }

    if (cfg.wa_send_url) {
      try {
        const u = new URL(cfg.wa_send_url, location.origin);
        u.searchParams.set('action', 'targets');
        u.searchParams.set('company_id', cid);
        const res = await fetch(u.toString(), { headers: { Accept: 'application/json' } });
        const j = await res.json();
        const convSel = document.getElementById('waConvSelect');
        const sessSel = document.getElementById('waSessionSelect');

        if (sessSel) {
          sessSel.innerHTML = '';
          const sessions = j.sessions || [];
          if (!sessions.length) {
            sessSel.innerHTML = '<option value="">Belum ada perangkat WA aktif</option>';
          } else {
            sessions.forEach((s) => {
              const opt = document.createElement('option');
              opt.value = s.session_key;
              opt.textContent = `${s.label}${s.phone_number ? ' (' + s.phone_number + ')' : ''} [${s.status}]`;
              sessSel.appendChild(opt);
            });
          }
        }
        if (convSel) {
          convSel.innerHTML = '';
          const convs = j.conversations || [];
          if (!convs.length) {
            convSel.innerHTML = '<option value="">Belum ada riwayat chat — gunakan "Kirim ke Nomor HP Baru"</option>';
          } else {
            convs.forEach((c) => {
              const opt = document.createElement('option');
              opt.value = String(c.id);
              const tag = c.is_group ? '[Grup] ' : '';
              opt.textContent = `${tag}${c.contact_name}${c.phone ? ' (' + c.phone + ')' : ''} • ${c.session_label}`;
              convSel.appendChild(opt);
            });
          }
        }
        const sendBtn = document.getElementById('btnConfirmWaSend');
        if (sendBtn) sendBtn.disabled = !j.can_reply;
        if (!j.can_reply) {
          showWaAlert('Akun Anda belum punya akses kirim di WA Omnichannel perusahaan ini. Gunakan tombol "Buka WA Web (Teks)" di kiri bawah.', 'warning');
        }
      } catch (e) {
        showWaAlert('Gagal memuat daftar chat WhatsApp.', 'danger');
      }
    }
  }

  async function confirmWaSend() {
    if (!cfg.wa_send_url || !waPendingDataUrl) return;
    const btn = document.getElementById('btnConfirmWaSend');
    const isPhone = document.getElementById('waModePhone')?.checked;
    const capVal = document.getElementById('waCaptionInput')?.value || '';

    const fd = new FormData();
    fd.set('csrf_token', cfg.csrf_token || '');
    fd.set('company_id', cid);
    fd.set('target_mode', isPhone ? 'phone' : 'conversation');
    fd.set('caption', capVal);
    fd.set('image_base64', waPendingDataUrl);
    fd.set('filename', waPendingFilename);

    if (isPhone) {
      fd.set('session_key', document.getElementById('waSessionSelect')?.value || '');
      fd.set('phone', document.getElementById('waPhoneInput')?.value || '');
    } else {
      fd.set('conversation_id', document.getElementById('waConvSelect')?.value || '');
    }

    const orig = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Mengirim...';
    try {
      const res = await fetch(cfg.wa_send_url, { method: 'POST', body: fd });
      const j = await res.json();
      if (!res.ok || !j.ok) throw new Error(j.error || 'Gagal mengirim ke WhatsApp.');
      showWaAlert(`Berhasil terkirim ke WhatsApp! (Pesan #${j.message_id || 'OK'})`, 'success');
    } catch (err) {
      showWaAlert(err.message || 'Gagal mengirim pesan.', 'danger');
    } finally {
      btn.disabled = false;
      btn.innerHTML = orig;
    }
  }

  // =========================================================================
  // DB PRESETS CRUD
  // =========================================================================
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
    if (state.mode === 'carousel') return state.cr;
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

  // =========================================================================
  // DATA PULL: TRAVEL, PO BUS ARMADA & PAKET WISATA
  // =========================================================================
  function setScheduleInfo(msg) {
    const infoEl = document.getElementById('scToursInfo');
    if (!infoEl) return;
    infoEl.classList.remove('d-none');
    infoEl.textContent = msg;
  }

  function renderTravelRouteOptions() {
    const sel = document.getElementById('scTravelRoute');
    if (!sel) return;
    const kw = String(document.getElementById('scTravelSearch')?.value || '').trim().toLowerCase();
    const routes = travelCache.routes || [];
    const filtered = kw
      ? routes.filter((r) => (`${r.name} ${r.code} ${r.pickup_city} ${r.delivery_city}`).toLowerCase().includes(kw))
      : routes;

    sel.innerHTML = '';
    if (!filtered.length) {
      sel.innerHTML = '<option value="">Tidak ada rute Travel aktif</option>';
      return;
    }
    filtered.slice(0, 80).forEach((r) => {
      const opt = document.createElement('option');
      opt.value = String(r.id);
      opt.textContent = `${r.name} (${r.price_text})`;
      sel.appendChild(opt);
    });
  }

  function applyTravelCitySelection() {
    const citySel = document.getElementById('scTravelCity');
    const cityId = citySel?.value || '';
    const routes = travelCache.routes || [];
    if (!routes.length) {
      setScheduleInfo('Belum ada data rute Travel aktif di perusahaan ini — silakan isi manual.');
      return;
    }
    const chosen = cityId
      ? routes.filter((r) => String(r.pickup_city_id) === String(cityId))
      : routes;
    const cityObj = (travelCache.origin_cities || []).find((c) => String(c.id) === String(cityId));
    const cityName = cityObj?.name || chosen[0]?.pickup_city || 'JABODETABEK';

    const maxR = state.sc.ratio === '1:1' ? 6 : 8;
    const pick = chosen.slice(0, maxR);
    let minP = null;
    pick.forEach((r) => {
      if (r.base_price > 0 && (minP === null || r.base_price < minP)) minP = r.base_price;
    });
    const minText = minP ? (minP >= 1000000 ? `Rp ${(minP / 1000000).toFixed(1)} Jt` : `Rp ${Math.round(minP / 1000)}K`) : 'TERJANGKAU';

    state.sc.badge = 'TRAVEL DOOR TO DOOR';
    state.sc.scriptTop = 'Berangkat Setiap Hari';
    state.sc.title = `TRAVEL DARI ${cityName.toUpperCase()}`;
    state.sc.duration = 'JEMPUT DEPAN RUMAH • VIA TOL';
    state.sc.priceLine = `MULAI ${minText} / SEAT`;
    state.sc.cardHeading = 'DAFTAR RUTE & TARIF POPULER';
    state.sc.metaLabel1 = 'AREA JEMPUT';
    state.sc.meetingPoint = `${cityName} & Sekitarnya (Door to Door)`;
    state.sc.metaLabel2 = 'FASILITAS';
    state.sc.facilities = 'Full AC • Reclining Seat • Audio/Charger • Driver Ramah';
    state.sc.rowsText = pick.map((r) => `${r.name} | ${r.price_text} | ${r.times_badge}`).join('\n');

    captionDirty = false;
    syncFormInputs();
    render();
    setScheduleInfo(`Terisi ${pick.length} rute Travel asal ${cityName} dari database.`);
  }

  function applyTravelRouteSelection() {
    const sel = document.getElementById('scTravelRoute');
    const route = (travelCache.routes || []).find((r) => String(r.id) === (sel?.value || ''));
    if (!route) {
      setScheduleInfo('Pilih rute Travel terlebih dahulu.');
      return;
    }

    const tariffs = Array.isArray(route.tariffs) && route.tariffs.length
      ? route.tariffs
      : [{ category: 'Travel Reguler', price_text: route.price_text, seat_capacity: 10, note: 'Per Seat' }];

    state.sc.badge = 'TARIF & JADWAL TRAVEL';
    state.sc.scriptTop = '24 Jam Door to Door';
    state.sc.title = String(route.name || 'TRAVEL').toUpperCase();
    state.sc.duration = route.time_count > 0 ? `JAM: ${route.times_preview}` : 'BERANGKAT SETIAP HARI';
    state.sc.priceLine = `MULAI ${route.price_text} / SEAT`;
    state.sc.cardHeading = 'PILIHAN LAYANAN & KELAS TARIF';
    state.sc.metaLabel1 = 'RUTE PERJALANAN';
    state.sc.meetingPoint = `${route.pickup_city || 'Asal'} ⇄ ${route.delivery_city || 'Tujuan'} (Door to Door)`;
    state.sc.metaLabel2 = 'JADWAL';
    state.sc.facilities = route.time_count > 0
      ? `Berangkat: ${route.times.slice(0, 7).join(', ')}`
      : 'Berangkat Fleksibel Pagi • Siang • Sore • Malam';

    state.sc.rowsText = tariffs.slice(0, 8).map((t) => {
      const cat = t.category.replace(/^Carter Drop /i, 'Carter ');
      const cap = t.seat_capacity > 0 ? `${t.seat_capacity} Seat` : 'Door to Door';
      return `${cat} | ${t.price_text} | ${cap}`;
    }).join('\n');

    // Isi Kartu Dual-Harga otomatis dari tarif Reguler vs Carter rute ini
    const t0 = tariffs[0];
    const tAlt = tariffs.find((t) => /carter|drop|private/i.test(t.category)) || tariffs[1] || t0;
    if (t0) {
      state.sc.opt1Title = String(t0.category).replace(/^Travel\s+/i, '').toUpperCase().slice(0, 26) || 'TRAVEL REGULER';
      state.sc.opt1Sub = t0.seat_capacity > 0 ? `${t0.seat_capacity} Seat • Per Kursi` : 'Harga Per Kursi';
      state.sc.opt1Price = t0.price_text;
    }
    if (tAlt && tAlt !== t0) {
      state.sc.opt2Title = String(tAlt.category).replace(/^Carter Drop\s*/i, 'CARTER ').toUpperCase().slice(0, 26);
      state.sc.opt2Sub = tAlt.seat_capacity > 0 ? `Private ${tAlt.seat_capacity} Seat` : 'Private 1 Mobil';
      state.sc.opt2Price = tAlt.price_text;
    } else {
      state.sc.opt2Title = 'CARTER DROP';
      state.sc.opt2Sub = 'Private 1 Mobil Antar Alamat';
      state.sc.opt2Price = 'Hubungi Admin';
    }

    captionDirty = false;
    syncFormInputs();
    render();
    setScheduleInfo(`Terisi tarif & jam rute "${route.name}" (${tariffs.length} kelas layanan).`);
  }

  function applyFleetSelection() {
    const sel = document.getElementById('scFleetSelect');
    const val = sel?.value || 'all';
    const groups = fleetCache.groups || [];
    if (!groups.length) {
      setScheduleInfo('Belum ada armada aktif di database untuk perusahaan ini.');
      return;
    }

    if (val === 'all') {
      state.sc.badge = 'PO BUS & ARMADA';
      state.sc.scriptTop = 'Armada Nyaman & Terawat';
      state.sc.title = `ARMADA ${shortBrand.toUpperCase()}`;
      state.sc.duration = `TOTAL ${fleetCache.total_units} UNIT SIAP BERANGKAT`;
      state.sc.priceLine = 'HARGA TERBAIK • CREW PROFESIONAL';
      state.sc.cardHeading = 'DAFTAR ARMADA & KAPASITAS SEAT';
      state.sc.metaLabel1 = 'LAYANAN';
      state.sc.meetingPoint = 'Study Tour • Ziarah • Gathering • Carter Drop • Wisata';
      state.sc.metaLabel2 = 'FASILITAS';
      state.sc.facilities = groups[0].facilities || 'Full AC • Reclining Seat • Karaoke • Charger';
      state.sc.rowsText = groups.slice(0, 8).map((g) => (
        `${g.short_label} | ${g.seat_label} | ${g.unit_count} Unit Ready`
      )).join('\n');

      // Isi Kartu Dual-Harga untuk perbandingan kategori armada (mis. Medium vs Big Bus)
      const med = groups.find((x) => /medium/i.test(x.cat_name) || (x.max_seat >= 25 && x.max_seat <= 38)) || groups[groups.length - 1];
      const big = groups.find((x) => /big/i.test(x.cat_name) || x.max_seat >= 45) || groups[0];
      if (med) {
        state.sc.opt1Title = String(med.cat_name || med.short_label).toUpperCase().slice(0, 26);
        state.sc.opt1Sub = `${med.seat_label} • ${med.unit_count} Unit`;
        state.sc.opt1Price = med.unit_count + ' Unit Ready';
      }
      if (big && big !== med) {
        state.sc.opt2Title = String(big.cat_name || big.short_label).toUpperCase().slice(0, 26);
        state.sc.opt2Sub = `${big.seat_label} • ${big.unit_count} Unit`;
        state.sc.opt2Price = big.unit_count + ' Unit Ready';
      }

      captionDirty = false;
      syncFormInputs();
      render();
      setScheduleInfo(`Terisi ${Math.min(8, groups.length)} tipe armada (total ${fleetCache.total_units} unit aktif).`);
      return;
    }

    const g = groups.find((x) => x.key === val);
    if (!g) return;
    state.sc.badge = 'UNIT PARIWISATA READY';
    state.sc.scriptTop = 'Armada Eksekutif';
    state.sc.title = g.short_label.toUpperCase();
    state.sc.duration = `KAPASITAS ${g.seat_label.toUpperCase()} • ${g.unit_count} UNIT READY`;
    state.sc.priceLine = g.max_year > 0 ? `TAHUN ARMADA S.D. ${g.max_year}` : 'SIAP PERJALANAN JAUH';
    state.sc.cardHeading = 'SPESIFIKASI & KEUNGGULAN UNIT';
    state.sc.metaLabel1 = 'COCOK UNTUK';
    state.sc.meetingPoint = 'Study Tour • Outing Kantor • Ziarah • Wisata Keluarga';
    state.sc.metaLabel2 = 'FASILITAS';
    state.sc.facilities = g.facilities;
    state.sc.rowsText = [
      `Kategori Unit | ${g.cat_name} | ${g.unit_count} Unit Aktif`,
      `Kapasitas Kursi | ${g.seat_label} | Reclining Seat`,
      `Kenyamanan Kabin | Full AC + Karaoke | TV LED & Sound`,
      `Daya & Bagasi | USB Charger | Bagasi Luas`,
    ].join('\n');

    captionDirty = false;
    syncFormInputs();
    render();
    setScheduleInfo(`Terisi detail armada "${g.display_name}".`);
  }

  async function loadSources() {
    if (!cfg.sources_url) return;
    try {
      const u = new URL(cfg.sources_url, location.origin);
      u.searchParams.set('company_id', cid);
      u.searchParams.set('type', 'all');
      const res = await fetch(u.toString(), { headers: { Accept: 'application/json' } });
      if (!res.ok) throw new Error('HTTP ' + res.status);
      const j = await res.json();
      if (!j.ok) return;
      sourcesLoaded = true;

      travelCache = j.travel || { origin_cities: [], routes: [] };
      fleetCache = j.fleet || { total_units: 0, groups: [], categories: [] };

      const citySel = document.getElementById('scTravelCity');
      if (citySel) {
        citySel.innerHTML = '';
        if (!travelCache.origin_cities.length) {
          citySel.innerHTML = '<option value="">Belum ada rute Travel aktif</option>';
        } else {
          travelCache.origin_cities.forEach((c) => {
            const opt = document.createElement('option');
            opt.value = String(c.id);
            opt.textContent = `Dari ${c.name} (${c.route_count} rute)`;
            citySel.appendChild(opt);
          });
        }
      }
      renderTravelRouteOptions();

      const fleetSel = document.getElementById('scFleetSelect');
      if (fleetSel) {
        fleetSel.innerHTML = '';
        if (!fleetCache.groups.length) {
          fleetSel.innerHTML = '<option value="">Belum ada armada aktif — isi manual</option>';
        } else {
          const allOpt = document.createElement('option');
          allOpt.value = 'all';
          allOpt.textContent = `Ringkasan Semua Armada (${fleetCache.total_units} Unit Aktif)`;
          fleetSel.appendChild(allOpt);
          fleetCache.groups.forEach((g) => {
            const opt = document.createElement('option');
            opt.value = g.key;
            opt.textContent = `${g.display_name} (${g.unit_count} unit, ${g.seat_label})`;
            fleetSel.appendChild(opt);
          });
        }
      }
    } catch (e) {}
  }

  function applyTourSelection() {
    const sel = document.getElementById('scPkgSelect');
    if (!sel || !sel.value) return;
    const pkg = toursCache.find((p) => String(p.id) === sel.value);
    if (!pkg) return;

    const isOpen = pkg.trip_mode === 'open_trip';
    const isVib = VIBRANT_THEMES.includes(state.sc.theme);
    state.sc.badge = isOpen ? (isVib ? 'OPENTRIP' : 'JADWAL OPEN TRIP') : (isVib ? 'PRIVATE TRIP' : 'PAKET PRIVATE TRIP');
    state.sc.scriptTop = String(pkg.destination || (isOpen ? 'Open Trip Spesial' : 'Private Trip & Gathering')).trim();
    const cleanedTitle = String(pkg.destination || pkg.name || 'WISATA')
      .split(',')[0]
      .replace(/^(open\s+trip|private\s+trip|paket\s+wisata)\s+/i, '')
      .replace(/\s+\d+[hd]\d+[mn]$/i, '')
      .trim();
    const titleFormatted = state.sc.theme === 'flyer_story' ? cleanedTitle : cleanedTitle.toUpperCase();
    state.sc.title = titleFormatted || 'WISATA';
    state.sc.duration = pkg.duration_label || '2 HARI 1 MALAM';
    state.sc.priceLine = (pkg.headline_text || 'HUBUNGI ADMIN') + ' / ORANG';
    state.sc.cardHeading = (Array.isArray(pkg.highlights) && pkg.highlights.length && VIBRANT_THEMES.includes(state.sc.theme))
      ? 'DESTINASI & INCLUDE PAKET'
      : 'KEBERANGKATAN & DAFTAR HARGA';
    state.sc.metaLabel1 = 'MEETING POINT';
    state.sc.metaLabel2 = 'INCLUDE';

    if (Array.isArray(pkg.dual_options) && pkg.dual_options.length >= 2) {
      const o1 = pkg.dual_options[0];
      const o2 = pkg.dual_options[1];
      state.sc.opt1Title = o1.title || 'OPEN TRIP';
      state.sc.opt1Sub = o1.sub || '';
      state.sc.opt1Price = o1.price_text || 'Hubungi Admin';
      state.sc.opt2Title = o2.title || 'PRIVATE TRIP';
      state.sc.opt2Sub = o2.sub || '';
      state.sc.opt2Price = o2.price_text || 'Hubungi Admin';
      state.sc.meetingPoint = [o1.start_point, o2.start_point].filter(Boolean).join(' | ') || (pkg.meeting_point || 'Meeting Point Terkonfirmasi');
    } else {
      state.sc.meetingPoint = pkg.meeting_point || 'Meeting Point Terkonfirmasi';
    }

    let rows = [];
    if (VIBRANT_THEMES.includes(state.sc.theme) && Array.isArray(pkg.highlights) && pkg.highlights.length) {
      rows = pkg.highlights;
    } else if (isOpen && Array.isArray(pkg.schedules) && pkg.schedules.length) {
      rows = pkg.schedules.map((s) => `${s.date_label} | ${s.price_text} | ${s.note}`);
    } else if (Array.isArray(pkg.tiers) && pkg.tiers.length) {
      rows = pkg.tiers.map((t) => `${t.label} | ${t.price_text} | ${t.note}`);
    } else if (Array.isArray(pkg.schedules) && pkg.schedules.length) {
      rows = pkg.schedules.map((s) => `${s.date_label} | ${s.price_text} | ${s.note}`);
    }
    if (rows.length) {
      state.sc.rowsText = rows.slice(0, 8).join('\n');
    }

    captionDirty = false;
    syncFormInputs();
    render();
    setScheduleInfo(`Terisi otomatis dari paket "${pkg.name}" (${rows.length} baris jadwal/tier harga).`);
  }

  async function loadTours(applyNow = false) {
    if (!cfg.tours_url) return;
    const sel = document.getElementById('scPkgSelect');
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
          sel.innerHTML = '<option value="">Belum ada paket wisata aktif — pilih Tab Rute Travel / PO Bus</option>';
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
      setScheduleInfo('Gagal memuat katalog paket: ' + (err.message || 'error'));
    }
  }

  async function init() {
    syncFormInputs();
    wireControls();
    await loadLogoDataUri();
    loadDbPresets();
    loadTours(false);
    loadSources();
    if (document.fonts && document.fonts.ready) {
      document.fonts.ready.then(() => render()).catch(() => {});
    }
    render();
  }

  init();
})();
