// Fork-only: the built-in WhatsApp gateway (container coolify-whatsapp), started by App\Services\WhatsappGateway.
// It links one WhatsApp account through WhatsApp Web (scan the QR code in Settings > AI assistant),
// forwards incoming chats (and the owner's own "Message yourself" chat) to the app and sends the messages Coolify asks for.
// Every request in both directions carries the shared secret in the X-Whatsapp-Secret header.
const fs = require('node:fs');
const http = require('node:http');
const crypto = require('node:crypto');
const QRCode = require('qrcode');
const { Client, LocalAuth, MessageMedia } = require('whatsapp-web.js');
const { createCrm } = require('./crm.js');

const SECRET = process.env.SECRET || '';
const WEBHOOK_URL = process.env.WEBHOOK_URL || '';
const CRM_WEBHOOK_URL = process.env.CRM_WEBHOOK_URL || '';
const PORT = Number(process.env.PORT || 3000);

if (SECRET.length < 32) {
    console.error('SECRET is missing.');
    process.exit(1);
}

let state = 'starting';
let qr = null;
let me = null;
let meLid = null; // The linked account's private id (…@lid): newer WhatsApp uses it for the "Message yourself" chat.

const client = new Client({
    authStrategy: new LocalAuth({ dataPath: '/data' }),
    puppeteer: {
        executablePath: process.env.PUPPETEER_EXECUTABLE_PATH,
        args: ['--no-sandbox', '--disable-dev-shm-usage'],
    },
});

client.on('qr', async (code) => {
    state = 'qr';
    qr = await QRCode.toDataURL(code, { margin: 1, width: 280 });
});
client.on('ready', () => {
    state = 'ready';
    qr = null;
    me = client.info?.wid?.user ?? null;
    console.log('WhatsApp linked:', me);
    client.getContactLidAndPhone([client.info.wid._serialized])
        .then(([match]) => { meLid = match?.lid ?? null; })
        .catch(() => {});
});
// whatsapp-web.js can fail while it adds its listeners at start-up. It hides the error and never reports ready,
// although WhatsApp is connected. A second try works.
const attachEventListeners = client.attachEventListeners.bind(client);
client.attachEventListeners = async () => {
    for (let attempt = 1; ; attempt++) {
        let timer;
        try {
            return await Promise.race([
                attachEventListeners(),
                new Promise((_, reject) => { timer = setTimeout(() => reject(new Error('timed out')), 30_000); }),
            ]);
        } catch (error) {
            console.log(`WhatsApp listeners, try ${attempt} failed:`, error?.message ?? error);
            if (attempt === 5) {
                process.exit(1); // Docker starts it again.
            }
            await new Promise((resolve) => setTimeout(resolve, 2000));
        } finally {
            clearTimeout(timer);
        }
    }
};
client.on('auth_failure', () => { state = 'disconnected'; });
client.on('disconnected', (reason) => {
    console.log('WhatsApp disconnected:', reason);
    state = 'disconnected';
    me = null;
    // Exit so Docker restarts the container and a new QR code is shown.
    setTimeout(() => process.exit(1), 2000);
});

// Texts this gateway is sending: in the owner's "Message yourself" chat they come back as messages from me.
const outgoing = new Set();

/** The phone number behind a WhatsApp id. Many senders are now hidden behind a private id (…@lid): ask WhatsApp for those. */
async function numberOf(id) {
    if (id.endsWith('@lid')) {
        const [match] = await client.getContactLidAndPhone([id]).catch(() => []);
        if (match?.pn) {
            return String(match.pn).split('@')[0];
        }
    }
    return (await client.getContactById(id)).number;
}

/** Sends a text or a file to a phone number. */
async function send(to, content, options = {}) {
    const number = String(to || '').replace(/\D/g, '');
    const id = await client.getNumberId(number);
    if (!id) {
        throw Object.assign(new Error('This number is not on WhatsApp.'), { status: 404 });
    }
    const text = typeof content === 'string' ? content : String(options.caption || '');
    outgoing.add(text);
    setTimeout(() => outgoing.delete(text), 60_000);
    const message = await client.sendMessage(id._serialized, content, options);
    return { message, number: id.server === 'c.us' ? id.user : number };
}

const crm = createCrm({ client, MessageMedia, secret: SECRET, webhookUrl: CRM_WEBHOOK_URL, state: () => ({ state, me }), send, numberOf, templatesFile: '/data/crm-templates.json' });
if (CRM_WEBHOOK_URL) {
    client.on('message_reaction', async (reaction) => {
        const number = reaction.id.fromMe ? null : await numberOf(reaction.senderId).catch(() => null);
        if (number && await crmAnswer({ id: reaction.id._serialized, number, body: '' }).catch(() => null)) {
            await crm.onReaction(reaction);
        }
    });
    client.on('message_ack', crm.onAck);
}

// Files people send (documents and photos), kept for 15 minutes so the app can fetch the one it needs from GET /media/<id>.
const media = new Map();
const MEDIA_TYPES = ['document', 'image'];
// The app does not read these: it only says whether the CRM gets them.
const CRM_ONLY_TYPES = ['audio', 'ptt', 'video', 'sticker', 'location'];
const MAX_MEDIA_BYTES = 15 * 1024 * 1024;

// message_create also fires for messages sent from the linked phone, so the owner can use "Message yourself".
const mask = (id) => '…' + String(id || '').split('@')[0].slice(-4) + (String(id).includes('@lid') ? '@lid' : '');

/** Posts a message to the app. Tries again while the app restarts: it handles each message id only once. */
async function askApp(body) {
    for (let attempt = 1; ; attempt++) {
        const response = await fetch(WEBHOOK_URL, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-Whatsapp-Secret': SECRET },
            body: JSON.stringify(body),
            signal: AbortSignal.timeout(30_000),
        }).catch((error) => error);
        const retry = response instanceof Error || response.status >= 500 || response.status === 429;
        if (!retry) {
            return response;
        }
        if (attempt === 6) {
            throw response instanceof Error ? response : new Error(`HTTP ${response.status}`);
        }
        await new Promise((resolve) => setTimeout(resolve, 10_000));
    }
}

/** Asks the app about a message: the CRM should "answer" it, only "show" it, or (null) never see it, such as passwords and OTPs. */
async function crmAnswer(body) {
    const response = await askApp(body);
    console.log('Forwarded a message from', body.number ? '…' + String(body.number).slice(-4) : 'unknown', '->', response.status);
    return CRM_WEBHOOK_URL && response.ok ? (await response.json()).crm ?? null : null;
}

client.on('message_create', async (message) => {
    console.log('Event:', message.type, message.fromMe ? 'own' : 'incoming', 'from', mask(message.from), 'to', mask(message.to));
    const isMedia = MEDIA_TYPES.includes(message.type) && message.hasMedia && !message.fromMe;
    const crmOnly = CRM_WEBHOOK_URL && !message.fromMe && CRM_ONLY_TYPES.includes(message.type);
    if ((message.type !== 'chat' && !isMedia && !crmOnly) || message.from.endsWith('@g.us') || message.from === 'status@broadcast' || !WEBHOOK_URL) {
        return;
    }
    if (message.fromMe && outgoing.delete(message.body)) {
        return;
    }
    try {
        let number;
        if (message.fromMe) {
            const chat = await message.getChat();
            const ownIds = [client.info?.wid?._serialized, meLid].filter(Boolean);
            const self = message.to === message.from || ownIds.includes(message.to) || ownIds.includes(chat.id._serialized);
            if (!self) {
                return; // The owner writing to someone else.
            }
            number = me;
        } else {
            number = await numberOf(message.from);
        }
        let file = null;
        if (isMedia) {
            const download = await message.downloadMedia().catch(() => null);
            const size = download ? Math.floor(download.data.length * 3 / 4) : 0;
            if (download && size <= MAX_MEDIA_BYTES) {
                const id = crypto.randomUUID();
                media.set(id, { mimetype: download.mimetype, data: download.data, filename: download.filename || null });
                setTimeout(() => media.delete(id), 15 * 60_000);
                file = { id, mimetype: download.mimetype, filename: download.filename || null, size };
            }
        }
        // A photo or document comes with its caption as the body.
        const answer = await crmAnswer({ id: message.id._serialized, number: number || '', body: crmOnly ? '' : (message.body || ''), media: file, crm_menu: crm.hasMenu(number) });
        if (answer) {
            await crm.onMessage(message, answer === 'show');
        }
    } catch (error) {
        console.error('Could not forward a message:', error.message);
    }
});

function authorized(request) {
    const given = Buffer.from(String(request.headers['x-whatsapp-secret'] || ''));
    const expected = Buffer.from(SECRET);
    return given.length === expected.length && crypto.timingSafeEqual(given, expected);
}

function reply(response, status, body) {
    response.writeHead(status, { 'Content-Type': 'application/json' });
    response.end(JSON.stringify(body));
}

function readJson(request) {
    return new Promise((resolve, reject) => {
        let data = '';
        request.on('data', (chunk) => {
            data += chunk;
            if (data.length > 25_000_000) { // Room for a document of about 15 MB as base64.
                request.destroy();
                reject(new Error('Too large'));
            }
        });
        request.on('end', () => {
            try { resolve(JSON.parse(data || '{}')); } catch (error) { reject(error); }
        });
    });
}

http.createServer(async (request, response) => {
    if (request.url.startsWith('/graph/')) {
        return crm.handle(request, response, readJson); // Has its own token.
    }
    if (!authorized(request)) {
        return reply(response, 401, { error: 'unauthorized' });
    }
    try {
        if (request.method === 'GET' && request.url === '/status') {
            return reply(response, 200, { state, qr, me, crm: Boolean(CRM_WEBHOOK_URL) });
        }
        if (request.method === 'POST' && request.url === '/send') {
            if (state !== 'ready') {
                return reply(response, 409, { error: 'WhatsApp is not linked.' });
            }
            const { to, text, file } = await readJson(request);
            if (file && file.data) {
                // A document (for example a PDF) with the text as its caption.
                const attachment = new MessageMedia(String(file.mimetype || 'application/pdf'), String(file.data), String(file.filename || 'document.pdf'));
                await send(to, attachment, { caption: String(text || ''), sendMediaAsDocument: true });
            } else {
                await send(to, String(text || ''));
            }
            crm.forgetMenu(to);
            return reply(response, 200, { sent: true });
        }
        if (request.method === 'GET' && request.url.startsWith('/media/')) {
            const file = media.get(decodeURIComponent(request.url.slice('/media/'.length)));
            return file ? reply(response, 200, file) : reply(response, 404, { error: 'This file is gone. Send it again.' });
        }
        // The owner's own 1:1 chats, for training a model on their style. Names are replaced by Me / Them; groups,
        // broadcasts and the bot's own chat are left out. Nothing is stored here: the caller gets it as JSON.
        if (request.method === 'GET' && request.url === '/export') {
            if (state !== 'ready') {
                return reply(response, 409, { error: 'WhatsApp is not linked.' });
            }
            const own = [client.info?.wid?._serialized, meLid].filter(Boolean);
            const pad = (n) => String(n).padStart(2, '0');
            const chats = [];
            for (const chat of (await client.getChats()).slice(0, 300)) {
                if (chat.isGroup || chat.id._serialized.endsWith('@broadcast') || own.includes(chat.id._serialized)) {
                    continue;
                }
                const messages = (await chat.fetchMessages({ limit: 500 })).filter((m) => m.type === 'chat' && m.body);
                if (!messages.some((m) => m.fromMe)) {
                    continue;
                }
                chats.push(messages.map((m) => {
                    const d = new Date(m.timestamp * 1000);
                    const when = `${pad(d.getDate())}/${pad(d.getMonth() + 1)}/${String(d.getFullYear()).slice(2)}, ${pad(d.getHours())}:${pad(d.getMinutes())}`;
                    return `${when} - ${m.fromMe ? 'Me' : 'Them'}: ${m.body}`;
                }).join('\n'));
            }
            return reply(response, 200, { chats });
        }
        if (request.method === 'POST' && request.url === '/logout') {
            await client.logout().catch(() => {});
            reply(response, 200, { ok: true });
            setTimeout(() => process.exit(0), 500);
            return;
        }
        reply(response, 404, { error: 'not found' });
    } catch (error) {
        reply(response, error.status || 500, { error: error.message });
    }
}).listen(PORT, () => console.log('WhatsApp gateway on port', PORT));

// A hard stop (server reboot) leaves Chromium's profile lock behind, and Chromium then refuses to start. Only this container uses the profile.
for (const name of ['SingletonLock', 'SingletonCookie', 'SingletonSocket']) {
    fs.rmSync(`/data/session/${name}`, { force: true });
}

client.initialize();
