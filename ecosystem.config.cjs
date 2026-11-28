// ecosystem.config.cjs
const cwd = '/home/acoficum-crm/htdocs/crm.acoficum.org';
const php = '/usr/bin/php8.4';

module.exports = {
  apps: [
    {
      name: 'crm-acoficum-worker',
      cwd,
      script: 'artisan',
      interpreter: php,
      args: 'queue:work --sleep=3 --tries=3 --backoff=60 --max-time=3600',
      instances: 1,
      autorestart: true,
      max_memory_restart: '512M',
      kill_timeout: 60000,
      out_file: `${cwd}/storage/logs/worker.log`,
      error_file: `${cwd}/storage/logs/worker-error.log`,
      merge_logs: true,
      time: true,
    },
    {
      name: 'crm-acoficum-scheduler',
      cwd,
      script: 'artisan',
      interpreter: php,
      args: 'schedule:work',
      instances: 1,
      autorestart: true,
      out_file: `${cwd}/storage/logs/scheduler.log`,
      error_file: `${cwd}/storage/logs/scheduler-error.log`,
      merge_logs: true,
      time: true,
    },
  ],
};