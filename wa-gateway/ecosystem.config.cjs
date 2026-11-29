module.exports = {
  apps: [
    {
      name: 'vsudotrans-wa-gateway',
      script: './server.js',
      cwd: __dirname,
      instances: 1,
      exec_mode: 'fork',
      autorestart: true,
      watch: false,
      max_memory_restart: '500M',
      min_uptime: '10s',
      max_restarts: 20,
      restart_delay: 4000,
      env: {
        NODE_ENV: 'production',
      },
    },
  ],
};
