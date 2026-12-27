/**
 * One connection per tab, opened only when a page listens and the server has
 * realtime switched on. Without it every page still works; it just does not
 * update by itself.
 */
const settings = window.__BOUGH_APP__?.realtime || null;
let connecting = null;

function connect() {
    connecting ??= Promise.all([import('laravel-echo'), import('pusher-js')]).then(([{ default: Echo }, { default: Pusher }]) => new Echo({
        broadcaster: 'reverb',
        Pusher,
        key: settings.key,
        wsHost: settings.host,
        wsPort: settings.port,
        wssPort: settings.port,
        forceTLS: settings.secure,
        enabledTransports: ['ws', 'wss'],
        authEndpoint: '/broadcasting/auth',
        auth: { headers: { 'X-CSRF-TOKEN': window.__BOUGH_APP__.csrf, Accept: 'application/json' } },
    }));

    return connecting;
}

const listeners = new Map();

/** Calls back on every change of the channel, and after a lost connection returns, since changes may have been missed. */
export function listen(channel, callback) {
    if (!settings) return () => {};

    let stopped = false;
    let detach = () => {};

    connect().then((echo) => {
        if (stopped) return;
        const callbacks = listeners.get(channel) || new Set();
        callbacks.add(callback);
        if (!listeners.has(channel)) {
            listeners.set(channel, callbacks);
            echo.private(channel).listen('.changed', () => callbacks.forEach((run) => run()));
        }
        const { connection } = echo.connector.pusher;
        let connectedBefore = connection.state === 'connected';
        const onState = ({ current }) => {
            if (current !== 'connected') return;
            if (connectedBefore) callback();
            connectedBefore = true;
        };
        connection.bind('state_change', onState);
        detach = () => {
            connection.unbind('state_change', onState);
            callbacks.delete(callback);
            if (!callbacks.size) {
                listeners.delete(channel);
                echo.leave(channel);
            }
        };
    }).catch(() => {});

    return () => {
        stopped = true;
        detach();
    };
}
