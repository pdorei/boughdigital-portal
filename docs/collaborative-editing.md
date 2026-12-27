# Writing together

Several people can write in the same piece at once. They see each other's text and cursor. The editor is Tiptap. Yjs and Hocuspocus keep the copies equal.

Without the collaboration server the same editor saves for one person at a time, and warns when someone else has saved.

## How it works

1. The browser asks the portal for a ticket. The ticket names the person, the workspace and the piece. It must be used within 60 seconds.
2. The collaboration server asks the portal whether the ticket is valid, and whether the person may type or only read.
3. It asks again for everyone every 5 seconds. Someone who loses access, signs out or changes their password is put out.
4. Laravel saves the text, through the same service as the normal editor. The server has no access to the database.

If the portal does not answer for 20 seconds, nobody can type until it does. Text typed during an interruption is merged afterwards.

The text is stored as plain text with simple marks, for example `## Heading` and `**bold**`. Word counts, versions, scores and the client portal use the same text.

## Settings

| Key | Where | Meaning |
|---|---|---|
| `COLLABORATION_URL` | Portal | Address for the browser, for example `wss://portal.example.com/collaborate` |
| `COLLABORATION_SECRET` | Portal and server | The same random value in both, at least 32 characters |
| `COLLABORATION_APP_URL` | Server | Address of the portal. Default: `APP_URL` |
| `COLLABORATION_HOST`, `COLLABORATION_PORT` | Server | Default `127.0.0.1` and `6402` |

Leave `COLLABORATION_URL` empty to switch it off.

## Running it

**It needs a server that can run Node.js 22 or later all the time.** File-only hosting cannot. The server runs from the portal folder and needs `node_modules`.

```ini
[program:portal-collaboration]
command=node /path/to/portal/collaboration/server.mjs
directory=/path/to/portal
user=www-data
autostart=true
autorestart=true
environment=COLLABORATION_APP_URL="https://portal.example.com",COLLABORATION_SECRET="…"
```

```nginx
location /collaborate {
    proxy_pass http://127.0.0.1:6402;
    proxy_http_version 1.1;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_read_timeout 120s;
}
```

`/collaboration/…` belongs to the portal: the server calls it to check tickets and save. Use another path for the browser, as above. `http://127.0.0.1:6402/health` shows whether the server is alive.

Run one collaboration server. Two would each hold their own copy of a piece.

## Tests

| Check | Result |
|---|---|
| Two Chrome sessions typing at the same time, and what is then in the database | PASS |
| Cursors, title, formatting, comments and restoring a version while open | PASS |
| Server killed while both type, then started again | PASS, merged once, nothing doubled |
| Made-up, missing and wrong tickets; roles without access | Refused |
| Losing access, signing out and submitting while it is open | PASS |
| Without the server | PASS, saves for one person |
| Typing in the first moment after a piece changed hands | PASS, after a fix |

In total 28 of 28 browser checks and 19 automated tests passed. The text format was checked with 60,036 generated lines, all unchanged after a round trip.

More than two people in one piece, and other browsers, were not tested.
