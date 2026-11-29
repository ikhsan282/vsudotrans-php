# VSudoTrans WA Gateway (Multi-Session Baileys + WebSocket)

Service Node.js ringan (~150–250 MB RAM untuk 4 nomor WhatsApp) yang berjalan di `127.0.0.1:3005`.

## 1. Setup di VPS Tencent (Ubuntu / Debian)
```bash
cd /var/www/vsudotrans/wa-gateway
npm install --omit=dev
cp .env.example .env
```

Isi `WA_GATEWAY_SECRET` yang **sama persis** (mis. `openssl rand -hex 32`) di dua file `.env`:
1. `vsudotrans/.env`:
   ```env
   WA_GATEWAY_URL=http://127.0.0.1:3005
   WA_GATEWAY_WS_URL=wss://vsudotrans.biz.id/wa-ws
   WA_GATEWAY_SECRET=isi_secret_sama
   WA_WEBHOOK_URL=http://127.0.0.1/api/wa/webhook.php
   ```
2. `vsudotrans/wa-gateway/.env`:
   ```env
   HOST=127.0.0.1
   PORT=3005
   WA_GATEWAY_SECRET=isi_secret_sama
   WA_WEBHOOK_URL=http://127.0.0.1/api/wa/webhook.php
   AUTH_DIR=./auth
   MAX_MEDIA_MB=15
   ```

## 2. Jalankan 24 Jam via PM2 + Log Rotate
```bash
npm install -g pm2
pm2 start ecosystem.config.cjs
pm2 save
pm2 startup
pm2 install pm2-logrotate
```

## 3. Reverse Proxy WebSocket di Nginx (Opsional — Realtime <200ms)
Tanpa konfigurasi ini pun inbox tetap jalan mulus via *Smart Delta Polling*. Untuk mengaktifkan **WebSocket Push instan**, tambahkan blok berikut di virtual host HTTPS Nginx `vsudotrans.biz.id`:
```nginx
location /wa-ws {
    proxy_pass http://127.0.0.1:3005/ws;
    proxy_http_version 1.1;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_set_header Host $host;
    proxy_read_timeout 3600s;
}
```
