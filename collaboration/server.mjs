import { Server } from '@hocuspocus/server';
import { getSchema } from '@tiptap/core';
import { prosemirrorJSONToYDoc, updateYFragment, yXmlFragmentToProsemirrorJSON } from '@tiptap/y-tiptap';
import * as Y from 'yjs';
import { toDoc, toText } from '../resources/js/editor/format.js';
import { baseExtensions } from '../resources/js/editor/schema.js';

/**
 * Passes typing between the browsers that have the same piece open. It has no
 * database access and makes no decisions: Laravel says who may join, checks
 * everyone again every few seconds, and does the saving.
 * See docs/collaborative-editing.md.
 */
const env = (name, fallback) => process.env[name] || fallback;
const APP = env('COLLABORATION_APP_URL', env('APP_URL', 'http://127.0.0.1:8000')).replace(/\/$/, '');
const SECRET = env('COLLABORATION_SECRET', '');
const CHECK_MS = 5000;
/** Without an answer from Laravel for this long nobody may type. */
const TRUST_MS = 20000;
const COLOURS = ['#2563eb', '#c2410c', '#7c3aed', '#0f766e', '#be185d', '#4d7c0f', '#0369a1', '#a16207'];

if (SECRET.length < 32) {
    console.error('Set COLLABORATION_SECRET to the same value as the portal, at least 32 characters.');
    process.exit(1);
}

const schema = getSchema(baseExtensions());
/** document name => { revision, title, body, typists: Map(ticket => true), checkedAt } */
const pieces = new Map();

class Refused extends Error {
    reason = 'permission-denied';
}

async function portal(step, data) {
    const response = await fetch(`${APP}/collaboration/${step}`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', Authorization: `Bearer ${SECRET}` },
        body: JSON.stringify(data),
        signal: AbortSignal.timeout(15000),
    });
    if ([403, 404].includes(response.status)) throw new Refused();
    // Only a save can be told what is wrong with it. Anything else that is not a clear yes is a no.
    if (response.status === 422 && step === 'store') return { status: 'invalid', message: (await response.json()).message };
    if (response.status !== 200) throw new Error(`The portal answered ${response.status} to ${step}.`);

    return response.json();
}

const fragment = (document) => document.getXmlFragment('default');
const bodyOf = (document) => toText(yXmlFragmentToProsemirrorJSON(fragment(document)));
const titleOf = (document) => String(document.getMap('meta').get('title') ?? '').trim();
const stateOf = (document) => Buffer.from(Y.encodeStateAsUpdate(document)).toString('base64');
const tell = (document, message) => document.broadcastStateless(JSON.stringify(message));
const isDirty = (document, piece) => titleOf(document) !== piece.title || bodyOf(document) !== piece.body;

/** Puts text that was saved elsewhere into the open document, changing only what differs. */
function apply(document, piece, text) {
    document.transact(() => {
        if (bodyOf(document) !== text.body) updateYFragment(document, fragment(document), schema.nodeFromJSON(toDoc(text.body)), { mapping: new Map(), isOMark: new Map() });
        if (titleOf(document) !== text.title) document.getMap('meta').set('title', text.title);
    }, { source: 'local', skipStoreHooks: true });
    Object.assign(piece, { revision: text.revision, title: text.title, body: bodyOf(document) });
    piece.typists.clear();
}

async function save(document) {
    const piece = pieces.get(document.name);
    if (!piece) return;
    // One save at a time; typing during a save is part of the next one.
    while (piece.saving) await piece.saving.catch(() => {});
    if (!isDirty(document, piece)) {
        tell(document, { type: 'saved', revision: piece.revision });

        return;
    }
    const [title, body] = [titleOf(document), bodyOf(document)];
    const typists = [...piece.typists.keys()];
    piece.saving = portal('store', { tickets: typists, title, body, revision: piece.revision, state: stateOf(document) });
    try {
        const result = await piece.saving;
        if (result.status === 'saved') {
            Object.assign(piece, { revision: result.revision, title, body });
            if (!isDirty(document, piece)) typists.forEach((ticket) => piece.typists.delete(ticket));
            tell(document, { type: 'saved', revision: result.revision, stage: result.stage, dirty: isDirty(document, piece) });
        } else if (result.status === 'invalid') {
            tell(document, { type: 'error', message: result.message });
        } else if (result.text) {
            apply(document, piece, result.text);
            tell(document, { type: 'replaced', refused: result.status === 'refused', revision: result.text.revision });
        } else {
            await check(document);
        }
    } catch (error) {
        tell(document, { type: 'error', message: 'The portal could not be reached. The text is kept here and saved as soon as it can be.' });
        throw error;
    } finally {
        piece.saving = null;
    }
}

/** Asks Laravel again what everyone here may do. */
async function check(document) {
    const piece = pieces.get(document.name);
    const connections = document.getConnections();
    if (!piece || !connections.length) return;
    let result;
    try {
        result = await portal('check', { tickets: connections.map(({ context }) => context.ticket), revision: piece.revision });
        piece.checkedAt = Date.now();
    } catch {
        if (Date.now() - piece.checkedAt > TRUST_MS) connections.forEach((connection) => setAccess(connection, false));

        return;
    }
    connections.forEach((connection, index) => {
        const access = result.access[index];
        if (!access.view) {
            piece.typists.delete(connection.context.ticket);
            connection.close({ code: 4403, reason: 'Forbidden' });
        } else {
            setAccess(connection, access.edit, result.stage);
        }
    });
    // Everything is up to date unless a save is under way, which finds out by itself.
    if (piece.saving) return;
    if (isDirty(document, piece)) {
        await save(document).catch(() => {});
    } else if (result.text && result.text.revision > piece.revision) {
        apply(document, piece, result.text);
        tell(document, { type: 'replaced', revision: result.text.revision });
    }
}

function setAccess(connection, edit, stage = null) {
    if (connection.readOnly === !edit && (!stage || connection.context.stage === stage)) return;
    connection.readOnly = !edit;
    connection.context.stage = stage;
    connection.sendStateless(JSON.stringify({ type: 'access', edit }));
}

const server = new Server({
    name: 'portal-collaboration',
    address: env('COLLABORATION_HOST', '127.0.0.1'),
    port: Number(env('COLLABORATION_PORT', 6402)),
    quiet: true,
    debounce: 1500,
    maxDebounce: 5000,
    authenticationTimeout: 10000,
    maxPendingDocuments: 3,
    websocketOptions: { maxPayload: 4 * 1024 * 1024 },

    async onAuthenticate({ token, documentName, connectionConfig }) {
        if (!token) throw new Refused();
        const { user, edit, ...start } = await portal('open', { ticket: token, document: documentName });
        if (!user?.id) throw new Refused();
        connectionConfig.readOnly = edit !== true;

        return { ticket: token, user, stage: null, start };
    },

    async onLoadDocument({ document, documentName, context }) {
        const { start } = context;
        let { state } = start;
        if (!state) {
            const first = prosemirrorJSONToYDoc(schema, toDoc(start.body), 'default');
            first.getMap('meta').set('title', start.title);
            ({ state } = await portal('seed', { ticket: context.ticket, state: stateOf(first), revision: start.revision }));
        }
        Y.applyUpdate(document, Buffer.from(state, 'base64'), { source: 'local', skipStoreHooks: true });
        const piece = { typists: new Map(), checkedAt: Date.now(), saving: null };
        pieces.set(documentName, piece);
        apply(document, piece, start);
    },

    async connected({ context }) {
        delete context.start;
    },

    /** Names come from the portal, so nobody can appear as someone else. */
    async beforeHandleAwareness({ states, context }) {
        states.forEach((state) => {
            state.user = { ...context.user, color: COLOURS[context.user.id % COLOURS.length], typing: Boolean(state.cursor) };
        });
    },

    async onChange({ documentName, context, transactionOrigin }) {
        if (transactionOrigin?.source === 'connection') pieces.get(documentName)?.typists.set(context.ticket, true);
    },

    onStoreDocument: ({ document }) => save(document),

    async onStateless({ payload, document }) {
        if (payload === 'save') await save(document).catch(() => {});
        if (payload === 'check') await check(document);
    },

    async afterUnloadDocument({ documentName }) {
        pieces.delete(documentName);
    },

    async onRequest({ request, response }) {
        if (request.url !== '/health') return;
        response.writeHead(200, { 'Content-Type': 'application/json' });
        response.end(JSON.stringify({ status: 'ok', documents: server.hocuspocus.getDocumentsCount(), connections: server.hocuspocus.getConnectionsCount() }));
        // Hocuspocus takes an empty rejection as "already answered".
        throw null;
    },
});

const timer = setInterval(() => server.hocuspocus.documents.forEach((document) => check(document).catch((error) => console.error(error.message))), CHECK_MS);
timer.unref();

await server.listen();
console.log(`Collaboration server on ${server.configuration.address}:${server.configuration.port} for ${APP}`);
