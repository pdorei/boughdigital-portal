# Realtime updates

With Laravel Reverb running, open pages update by themselves: tasks, pieces, inbox, outbox, leads, notifications, Upwork and the client portal. Without it the portal works as before, and people reload.

A message only says that something changed, for example “tasks in workspace 39”. It never contains data. The page then loads the change through the normal API, which checks access again.

## Who may listen

| Channel | Who |
|---|---|
| `user.{id}` | That person |
| `workspace.{id}.{topic}` | Members with the permission for the topic |
| `workspace.{id}.client.{id}` | People with access to that client |
| `platform.upwork` | Super Admins |

The rules are in `routes/channels.php`.

## Settings

| Key | Example | Meaning |
|---|---|---|
| `BROADCAST_CONNECTION` | `reverb` | `log` switches realtime off |
| `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET` | random values | Make your own. The key is visible in the browser, the secret is not |
| `REVERB_HOST`, `REVERB_PORT`, `REVERB_SCHEME` | `127.0.0.1`, `8080`, `http` | How Laravel reaches Reverb |
| `REVERB_PUBLIC_HOST`, `REVERB_PUBLIC_PORT`, `REVERB_PUBLIC_SCHEME` | `portal.example.com`, `443`, `https` | How the browser reaches it |
| `REVERB_SERVER_HOST`, `REVERB_SERVER_PORT` | `127.0.0.1`, `8080` | Where Reverb listens |
| `REVERB_ALLOWED_ORIGINS` | `portal.example.com` | Sites that may connect. Default: the host of `APP_URL` |

These are read when the page is served. A new build is not needed after a change.

## Running it

It needs a server with a shell. Keep it running with Supervisor:

```ini
[program:portal-reverb]
command=php /path/to/portal/artisan reverb:start
user=www-data
autostart=true
autorestart=true
```

Nginx passes the connection on:

```nginx
location /app {
    proxy_pass http://127.0.0.1:8080;
    proxy_http_version 1.1;
    proxy_set_header Host $host;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_read_timeout 120s;
}
```

Only the browser address goes through Nginx. Do not expose port 8080. After each release run `php artisan reverb:restart`.

## Tests

24 of 24 checks passed with five Chrome sessions open at the same time. They covered a new task, a notification, the client dashboard and an email approval appearing without a reload, six subscriptions that must be refused, and a forged signature.

## Limits

- A page that is already listening keeps listening until it is closed, even if the person loses access. The messages are empty and every load is refused, so they learn only that something changed.
- Reconnecting after Reverb was down was not tested separately.
