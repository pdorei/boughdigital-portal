#!/usr/bin/env python3
"""PHP packages on hosting with file access only (FTP). Used by .github/workflows/deploy.yml.

The new packages are uploaded beside the old ones, while the site keeps running,
and then put in place by renaming two folders. The previous packages stay as
"vendor_old", so going back is a rename as well.

  guard            stops before anything changes when the deploy could touch .env, storage or uploads
  stage <folder>   uploads the packages as vendor_new; does nothing when the server has them already
  switch           maintenance page on, new packages in place, old caches away
  finish           checks that .env and storage are still there, maintenance page off
  back             puts the previous packages back

Needs FTP_HOST, FTP_USER, FTP_PASSWORD. It never downloads .env and never prints a password.
"""
import ftplib
import hashlib
import io
import json
import os
import queue
import ssl
import sys
import threading
import time
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
MARKER = '.portal-packages'
INCOMING = '.portal-incoming'
STATE = '/.ftp-deploy-sync-state.json'
NOTE = '/storage/framework/deploy-check.json'
# Folders that hold files of the server itself. The deploy tool deletes a folder with everything in it as soon as it is gone from the repository.
KEEP = ('storage', 'public_html', 'bootstrap', 'vendor')
CACHES = ('config.php', 'routes-v7.php', 'events.php', 'packages.php', 'services.php')
DOWN = '/storage/framework/down'
PAGE = '/storage/framework/maintenance.php'
PAGE_TEXT = b"""<?php
http_response_code(503);
header('Retry-After: 120');
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
echo '<!doctype html><meta name="viewport" content="width=device-width"><title>Updating</title><p style="font:18px sans-serif;margin:20vh auto;max-width:32em;padding:0 1em">The portal is being updated. Please try again in a few minutes.</p>';
exit;
"""


class Tls(ftplib.FTP_TLS):
    """Many servers only accept a data connection that continues the TLS session of the control connection."""

    def ntransfercmd(self, cmd, rest=None):
        conn, size = ftplib.FTP.ntransfercmd(self, cmd, rest)
        if self._prot_p:
            conn = self.context.wrap_socket(conn, server_hostname=self.host, session=self.sock.session)
        return conn, size


def connect():
    host, port = os.environ['FTP_HOST'], int(os.environ.get('FTP_PORT', 21))
    user, password = os.environ['FTP_USER'], os.environ['FTP_PASSWORD']
    if os.environ.get('FTP_TLS') == 'true':
        ftp = Tls(context=ssl.create_default_context(), timeout=60)
        ftp.connect(host, port)
        ftp.login(user, password)
        ftp.prot_p()
    else:
        ftp = ftplib.FTP(timeout=60)
        ftp.connect(host, port)
        ftp.login(user, password)
    ftp.voidcmd('TYPE I')
    return ftp


def stop(message):
    print(f'::error::{message}')
    sys.exit(1)


def size(ftp, path):
    try:
        ftp.voidcmd('TYPE I')
        return ftp.size(path)
    except ftplib.error_perm:
        return None


def is_dir(ftp, path):
    here = ftp.pwd()
    try:
        ftp.cwd(path)
        return True
    except ftplib.error_perm:
        return False
    finally:
        ftp.cwd(here)


def read(ftp, path):
    out = io.BytesIO()
    try:
        ftp.retrbinary(f'RETR {path}', out.write)
    except ftplib.error_perm:
        return None
    return out.getvalue()


def write(ftp, path, data):
    ftp.storbinary(f'STOR {path}', io.BytesIO(data))


def remove(ftp, path):
    try:
        ftp.delete(path)
    except ftplib.error_perm:
        if size(ftp, path) is not None:
            raise


def names(ftp, path):
    """[(name, is folder)] of one folder, hidden files included."""
    lines = []
    here = ftp.pwd()
    ftp.cwd(path)
    try:
        try:
            ftp.retrlines('MLSD', lines.append)
            for line in lines:
                facts, _, name = line.partition(' ')
                kind = facts.lower().split('type=')[1].split(';')[0]
                if kind in ('dir', 'file') or kind.startswith('os.unix'):
                    yield name, kind == 'dir'
        except ftplib.error_perm:
            lines = []
            ftp.retrlines('LIST -a', lines.append)
            for line in lines:
                parts = line.split(None, 8)
                if len(parts) == 9 and parts[8] not in ('.', '..'):
                    yield parts[8].split(' -> ')[0], line[0] == 'd'
    finally:
        ftp.cwd(here)


def spread(work, handle):
    """Runs the work over a few connections. A server that allows fewer is no problem, as long as one works."""
    todo, errors, done = queue.Queue(), [], [0]
    for item in work:
        todo.put(item)
    total = todo.qsize()

    def run():
        ftp = None
        while not errors:
            try:
                item = todo.get_nowait()
            except queue.Empty:
                break
            for attempt in range(5):
                try:
                    ftp = ftp or connect()
                    handle(ftp, item)
                    done[0] += 1
                    if done[0] % 1000 == 0:
                        print(f'  {done[0]} of {total}', flush=True)
                    break
                except (OSError, EOFError, ftplib.Error) as error:
                    ftp = None
                    if attempt == 4:
                        errors.append(f'{item}: {error}')
                    time.sleep(2 ** attempt)
        if ftp:
            try:
                ftp.quit()
            except (OSError, EOFError, ftplib.Error):
                pass

    threads = [threading.Thread(target=run) for _ in range(int(os.environ.get('FTP_CONNECTIONS', 4)))]
    [thread.start() for thread in threads]
    [thread.join() for thread in threads]
    if errors:
        stop(f'FTP failed: {errors[0]}')


def remove_tree(ftp, path):
    if path not in ('/vendor_new', '/vendor_old'):
        raise ValueError(path)
    files, folders, look = [], [], [path]
    while look:
        folder = look.pop()
        folders.append(folder)
        for name, folder_too in names(ftp, folder):
            (look if folder_too else files).append(f'{folder}/{name}')
    print(f'Removing {path}: {len(files)} files', flush=True)
    spread(files, lambda connection, file: remove(connection, file))
    ftp = connect()
    for folder in sorted(folders, key=len, reverse=True):
        ftp.rmd(folder)
    ftp.quit()


def fingerprint(folder):
    digest = hashlib.sha256()
    for file in sorted(folder.rglob('*')):
        if file.is_file() and file.name != MARKER:
            digest.update(f'{file.relative_to(folder).as_posix()}\0{file.stat().st_size}\0'.encode())
    digest.update((ROOT / 'composer.lock').read_bytes())
    return digest.hexdigest().encode()


def guard():
    ftp = connect()
    for path in ('/artisan', '/public_html/index.php', '/.env'):
        if size(ftp, path) is None:
            stop(f'{path} is not on the server. This does not look like the folder of the portal, so nothing was changed.')
    for name in ('.env', 'vendor'):
        if (ROOT / name).exists():
            stop(f'{name} must not be in the folder that is deployed.')
    state = read(ftp, STATE)
    before = json.loads(state)['data'] if state else []
    for item in before:
        name = item['name'].strip('/')
        if name == '.env' or name.split('/')[0] == 'vendor':
            stop(f'The deploy tool thinks that it owns {name} on the server and could delete it. Nothing was changed.')
        if item['type'] == 'folder' and name.split('/')[0] in KEEP and not (ROOT / name).is_dir() and not name.startswith('public_html/build'):
            stop(f'The folder {name} is gone from the repository. The deploy tool would delete it on the server, with everything in it. Nothing was changed.')
    note = {'env': size(ftp, '/.env'), 'storage': sorted(name for name, folder in names(ftp, '/storage/app') if folder)}
    write(ftp, NOTE, json.dumps(note).encode())
    ftp.quit()
    print('The deploy cannot touch .env, storage or uploaded files.')


def stage(folder):
    folder = Path(folder).resolve()
    if not (folder / 'autoload.php').is_file():
        stop(f'{folder} holds no packages.')
    wanted = fingerprint(folder)
    ftp = connect()
    if read(ftp, f'/vendor/{MARKER}') == wanted:
        print('The server has these packages already.')
        return
    if read(ftp, f'/vendor_new/{MARKER}') == wanted:
        print('The new packages are already waiting on the server.')
        return
    # An upload of the same packages that was cut off goes on where it stopped.
    going_on = read(ftp, f'/vendor_new/{INCOMING}') == wanted
    if not going_on:
        for old in ('/vendor_new', '/vendor_old'):
            if is_dir(ftp, old):
                remove_tree(ftp, old)
        ftp = connect()
        ftp.mkd('/vendor_new')
        for path in sorted(item for item in folder.rglob('*') if item.is_dir()):
            ftp.mkd(f'/vendor_new/{path.relative_to(folder).as_posix()}')
        write(ftp, f'/vendor_new/{INCOMING}', wanted)
    files = [item for item in folder.rglob('*') if item.is_file()]
    print(f'Uploading {len(files)} files beside the current packages', flush=True)

    def upload(connection, file):
        target = f'/vendor_new/{file.relative_to(folder).as_posix()}'
        if going_on and size(connection, target) == file.stat().st_size:
            return
        with file.open('rb') as source:
            connection.storbinary(f'STOR {target}', source)
        if connection.size(target) != file.stat().st_size:
            raise ftplib.Error('The size on the server differs.')

    spread(files, upload)
    # Written last: only a complete upload has it.
    ftp = connect()
    write(ftp, f'/vendor_new/{MARKER}', wanted)
    remove(ftp, f'/vendor_new/{INCOMING}')
    ftp.quit()
    print('The new packages wait on the server. The site still runs on the old ones.')


def swap(ftp, new, current, old):
    had = is_dir(ftp, current)
    if had:
        ftp.rename(current, old)
    try:
        ftp.rename(new, current)
    except (OSError, ftplib.Error):
        if had:
            ftp.rename(old, current)
        raise


def clear_caches(ftp):
    for name in CACHES:
        remove(ftp, f'/bootstrap/cache/{name}')


def switch():
    ftp = connect()
    write(ftp, PAGE, PAGE_TEXT)
    write(ftp, DOWN, b'{"retry":120,"status":503}')
    if read(ftp, f'/vendor_new/{MARKER}'):
        swap(ftp, '/vendor_new', '/vendor', '/vendor_old')
        print('The new packages are in place. The previous ones are in vendor_old.')
    clear_caches(ftp)
    ftp.quit()


def finish():
    ftp = connect()
    note = json.loads(read(ftp, NOTE) or b'{}')
    now = {'env': size(ftp, '/.env'), 'storage': sorted(name for name, folder in names(ftp, '/storage/app') if folder)}
    if now['env'] != note.get('env') or not set(note.get('storage', [])) <= set(now['storage']):
        stop('.env or storage differs from before the deploy. The maintenance page stays on. Check the server.')
    if size(ftp, '/vendor/autoload.php') is None:
        stop('The PHP packages are missing. The maintenance page stays on.')
    clear_caches(ftp)
    for path in (NOTE, DOWN, PAGE):
        remove(ftp, path)
    ftp.quit()
    print('.env and storage are unchanged. The maintenance page is off.')


def back():
    ftp = connect()
    if not is_dir(ftp, '/vendor_old'):
        stop('There are no previous packages on the server.')
    swap(ftp, '/vendor_old', '/vendor', '/vendor_new')
    clear_caches(ftp)
    ftp.quit()
    print('The previous packages are back.')


if __name__ == '__main__':
    commands = {'guard': guard, 'stage': stage, 'switch': switch, 'finish': finish, 'back': back}
    if len(sys.argv) < 2 or sys.argv[1] not in commands:
        sys.exit(__doc__)
    commands[sys.argv[1]](*sys.argv[2:])
