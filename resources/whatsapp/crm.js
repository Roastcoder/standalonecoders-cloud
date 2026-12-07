// Fork-only: lets the CRM (App\Services\CrmServer) use this gateway as if it were Meta's WhatsApp Cloud API.
// The CRM calls /graph/... with a Bearer token; incoming chats, reactions and delivery ticks go to its webhook, signed
// the way Meta signs them. Only message templates are stored here, and files are downloaded from WhatsApp only when
// the CRM asks for them.
const crypto = require('node:crypto');
const fs = require('node:fs');

// Fixed ids of the one linked number. App\Services\CrmServer uses the same ones.
const PHONE_ID = '100000000000001';
const ACCOUNT_ID = '100000000000002';
const MENU_HOURS = 24;
const MAX_FILE_BYTES = 64 * 1024 * 1024;
const STATUS = { 1: 'sent', 2: 'delivered', 3: 'read', 4: 'read' };
const MEDIA = { image: 'image', video: 'video', document: 'document', audio: 'audio', ptt: 'audio', sticker: 'sticker' };

const derive = (secret, name) => crypto.createHmac('sha256', secret).update(name).digest('hex');
const digits = (value) => String(value || '').replace(/\D/g, '');

class GraphError extends Error {
    constructor(message, status = 400, code = 100) {
        super(message);
        this.status = status;
        this.code = code;
    }
}

/** The layout of a WhatsApp template: bold header, body, options, small footer. Options are numbered: WhatsApp Web has no buttons. */
function layout({ header, body, links = [], options, footer }) {
    const number = (n) => (n === 10 ? '🔟' : String(n).replace(/\d/g, (digit) => `${digit}\uFE0F\u20E3`));
    const lines = options.map((option, index) => `${number(index + 1)} ${option.title}${option.description ? `\n_${option.description}_` : ''}`);
    const note = footer || (options.length ? 'Reply with a number' : '');

    return [header && `*${header}*`, body, links.join('\n'), lines.join('\n'), note && `_${note}_`].filter(Boolean).join('\n\n');
}

/** Buttons and lists as numbered options. */
function interactiveToText(interactive) {
    const action = interactive.action || {};
    const options = interactive.type === 'list'
        ? (action.sections || []).flatMap((section) => section.rows || [])
        : (action.buttons || []).map((button) => button.reply || {});
    if (!options.length) {
        throw new GraphError('This kind of message is not supported on a linked WhatsApp number.');
    }
    const text = layout({ header: interactive.header?.text, body: interactive.body?.text, options, footer: interactive.footer?.text });

    return { text, type: interactive.type === 'list' ? 'list_reply' : 'button_reply', options };
}

/** WhatsApp Web has no templates either: fill one in and send it as a normal message. Quick replies become numbered options. */
function templateToText(template, components = []) {
    const part = (type) => template.components.find((component) => component.type === type);
    const fill = (text, parameters = []) => String(text).replace(/\{\{\s*(\d+)\s*\}\}/g, (_, n) => {
        const value = parameters[n - 1]?.text;
        if (value === undefined || value === '') {
            throw new GraphError(`The template "${template.name}" needs a value for {{${n}}}.`, 400, 132000);
        }

        return value;
    });
    const given = (type, index) => components.find((component) => String(component.type).toLowerCase() === type && (index === undefined || Number(component.index) === index))?.parameters;
    const buttons = part('BUTTONS')?.buttons || [];
    const links = buttons.map((button, index) => {
        switch (button.type) {
            case 'URL': return `${button.text}: ${fill(button.url, given('button', index))}`;
            case 'PHONE_NUMBER': return `${button.text}: ${button.phone_number}`;
            case 'COPY_CODE': return `${button.text}: ${given('button', index)?.[0]?.coupon_code ?? [button.example].flat()[0]}`;
        }
    }).filter(Boolean);
    const options = buttons.map((button, index) => ({ id: given('button', index)?.[0]?.payload || button.text, title: button.text, type: button.type })).filter((option) => option.type === 'QUICK_REPLY');
    const header = part('HEADER');
    const text = layout({ header: header && fill(header.text, given('header')), body: fill(part('BODY').text, given('body')), links, options, footer: part('FOOTER')?.text });

    return { text, type: 'button_reply', options };
}

/**
 * @param gateway.client   the whatsapp-web.js client
 * @param gateway.state    () => { state, me }
 * @param gateway.send     (to, content, options) => { message, number }; throws when the number is not on WhatsApp
 * @param gateway.numberOf (id) => phone number behind a WhatsApp id
 * @param gateway.templatesFile where the CRM's message templates are kept
 * @param gateway.templateDelay ms between two template messages: WhatsApp blocks numbers that send in bulk
 */
function createCrm({ client, MessageMedia, secret, webhookUrl, state, send, numberOf, templatesFile, fetch = globalThis.fetch, ackDelay = 2000, templateDelay = 3000 }) {
    const token = derive(secret, 'crm-token');
    const appSecret = derive(secret, 'crm-webhook');
    // shortcut: both are lost on a restart (an old menu or tick is then ignored); store them in /data if that matters.
    const menus = new Map(); // number -> the options last sent to it
    const sent = new Map(); // id of a message the CRM sent -> number

    const keep = (map, key, value) => {
        map.delete(key);
        map.set(key, value);
        if (map.size > 5000) {
            map.delete(map.keys().next().value);
        }
    };

    const hasMenu = (number) => {
        const menu = menus.get(digits(number));
        return Boolean(menu) && Date.now() - menu.at < MENU_HOURS * 3600_000;
    };

    const readTemplates = () => (fs.existsSync(templatesFile) ? JSON.parse(fs.readFileSync(templatesFile, 'utf8')) : []);
    const writeTemplates = (templates) => {
        fs.writeFileSync(`${templatesFile}.new`, JSON.stringify(templates));
        fs.renameSync(`${templatesFile}.new`, templatesFile);
    };
    const checkTemplate = (components) => {
        if (!Array.isArray(components) || !components.some((component) => component.type === 'BODY' && component.text)) {
            throw new GraphError('A template needs a body.');
        }
        if (components.some((component) => component.type === 'HEADER' && component.format !== 'TEXT')) {
            throw new GraphError('On a linked WhatsApp number a template header can only be text.');
        }

        return components;
    };

    // There is nobody to review a template here: it is approved at once.
    function createTemplate({ name, language, category, components }) {
        const templates = readTemplates();
        if (!name || !language) {
            throw new GraphError('A template needs a name and a language.');
        }
        if (templates.some((template) => template.name === name && template.language === language)) {
            throw new GraphError('A template with this name and language already exists.', 400, 2388024);
        }
        const template = { id: String(Date.now()) + crypto.randomInt(100, 999), name, language, category, status: 'APPROVED', components: checkTemplate(components) };
        writeTemplates([...templates, template]);

        return { id: template.id, status: template.status, category };
    }

    function editTemplate(id, { category, components }) {
        const templates = readTemplates();
        const template = templates.find((item) => item.id === id);
        if (!template) {
            throw new GraphError('This template does not exist.', 404);
        }
        Object.assign(template, { components: checkTemplate(components), ...(category && { category }) });
        writeTemplates(templates);
        // The CRM marks an edited template as waiting for review once it has this answer.
        setTimeout(() => push({ event: 'APPROVED', message_template_id: id, message_template_name: template.name, message_template_language: template.language }, 'message_template_status_update'), ackDelay);

        return { success: true };
    }

    function deleteTemplate(query) {
        const id = query.get('hsm_id');
        writeTemplates(readTemplates().filter((template) => template.name !== query.get('name') || (id && template.id !== id)));

        return { success: true };
    }

    let lastTemplate = Promise.resolve();
    const templateTurn = () => {
        const turn = lastTemplate;
        lastTemplate = turn.then(() => new Promise((resolve) => setTimeout(resolve, templateDelay)));

        return turn;
    };

    async function push(value, field = 'messages') {
        const body = JSON.stringify({
            object: 'whatsapp_business_account',
            entry: [{ id: ACCOUNT_ID, changes: [{ field, value: { messaging_product: 'whatsapp', metadata: { display_phone_number: state().me || '', phone_number_id: PHONE_ID }, ...value } }] }],
        });
        const signature = 'sha256=' + crypto.createHmac('sha256', appSecret).update(body).digest('hex');
        try {
            const response = await fetch(webhookUrl, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Hub-Signature-256': signature }, body, signal: AbortSignal.timeout(15_000) });
            if (!response.ok) {
                console.error('The CRM refused an event:', response.status);
            }
        } catch {
            // The CRM is not running.
        }
    }

    const isPerson = (id) => /@(c\.us|lid)$/.test(String(id));
    const receive = (number, name, message) => push({ contacts: [{ wa_id: number, profile: { name: name || number } }], messages: [{ from: number, ...message }] });

    /** @param showOnly another bot answers this message: the CRM saves it and stays quiet */
    async function onMessage(message, showOnly = false) {
        if (message.fromMe || !isPerson(message.from)) {
            return;
        }
        const payload = { id: message.id._serialized, timestamp: String(message.timestamp), ...(showOnly && { answered_elsewhere: true }) };
        const number = digits(await numberOf(message.from));
        if (!number) {
            return;
        }
        if (MEDIA[message.type] && message.hasMedia) {
            payload.type = MEDIA[message.type];
            payload[payload.type] = {
                id: 'm' + Buffer.from(message.id._serialized).toString('base64url'),
                mime_type: message._data?.mimetype || 'application/octet-stream',
                ...(message.body && { caption: message.body }),
                ...(message._data?.filename && { filename: message._data.filename }),
            };
        } else if (message.type === 'location' && message.location) {
            const { latitude, longitude, name, address } = message.location;
            Object.assign(payload, { type: 'location', location: { latitude: Number(latitude), longitude: Number(longitude), name, address } });
        } else if (message.type === 'chat') {
            const menu = !showOnly && hasMenu(number) ? menus.get(number) : null;
            const answer = message.body.trim().toLowerCase();
            const option = menu?.options.find((item, index) => answer === String(index + 1) || answer === String(item.title).toLowerCase());
            if (option) {
                menus.delete(number);
                Object.assign(payload, { type: 'interactive', interactive: { type: menu.type, [menu.type]: { id: option.id, title: option.title } } });
            } else {
                Object.assign(payload, { type: 'text', text: { body: message.body } });
            }
        } else {
            return;
        }
        if (message.hasQuotedMsg) {
            const quoted = await message.getQuotedMessage().catch(() => null);
            if (quoted) {
                payload.context = { id: quoted.id._serialized };
            }
        }
        await receive(number, message._data?.notifyName, payload);
    }

    async function onReaction(reaction) {
        if (reaction.id.fromMe || !isPerson(reaction.msgId?.remote?._serialized ?? reaction.msgId?.remote)) {
            return;
        }
        const number = digits(await numberOf(reaction.senderId));
        if (number) {
            await receive(number, null, { id: reaction.id._serialized, timestamp: String(reaction.timestamp), type: 'reaction', reaction: { message_id: reaction.msgId._serialized, emoji: reaction.reaction || '' } });
        }
    }

    function onAck(message, ack) {
        const id = message.id._serialized;
        // Wait a little: the tick can arrive before the CRM has saved the message it belongs to.
        setTimeout(() => {
            if (STATUS[ack] && sent.has(id)) {
                push({ statuses: [{ id, status: STATUS[ack], timestamp: String(Math.floor(Date.now() / 1000)), recipient_id: sent.get(id) }] });
            }
        }, ackDelay);
    }

    async function findMessage(id) {
        const message = await client.getMessageById(String(id)).catch(() => null);
        if (!message) {
            throw new GraphError('This message is no longer on the linked phone.', 404);
        }

        return message;
    }

    async function sendMessage(body) {
        if (body.status === 'read') {
            const chat = await (await findMessage(body.message_id)).getChat();
            await chat.sendSeen();
            if (body.typing_indicator) {
                await chat.sendStateTyping();
            }

            return { success: true };
        }
        if (body.type === 'reaction') {
            await (await findMessage(body.reaction?.message_id)).react(body.reaction.emoji || '');

            return { messages: [{ id: `reaction-${crypto.randomUUID()}` }] };
        }
        const options = body.context?.message_id ? { quotedMessageId: body.context.message_id } : {};
        let content;
        let menu = null;
        if (body.type === 'text') {
            content = String(body.text?.body || '');
        } else if (body.type === 'interactive') {
            menu = interactiveToText(body.interactive || {});
            content = menu.text;
        } else if (['image', 'video', 'document', 'audio'].includes(body.type) && body[body.type]?.link) {
            const file = body[body.type];
            const response = await fetch(file.link, { signal: AbortSignal.timeout(60_000) });
            if (!response.ok || Number(response.headers.get('content-length')) > MAX_FILE_BYTES) {
                throw new GraphError('The file could not be downloaded or is too large.', 400, 131053);
            }
            const mimetype = (response.headers.get('content-type') || 'application/octet-stream').split(';')[0];
            const filename = file.filename || decodeURIComponent(new URL(file.link).pathname.split('/').pop());
            content = new MessageMedia(mimetype, Buffer.from(await response.arrayBuffer()).toString('base64'), filename);
            Object.assign(options, { caption: file.caption, sendMediaAsDocument: body.type === 'document', sendAudioAsVoice: mimetype === 'audio/ogg' });
        } else if (body.type === 'template') {
            const { name, language, components } = body.template || {};
            const template = readTemplates().find((item) => item.name === name && item.language === language?.code);
            if (!template) {
                throw new GraphError('This template does not exist. Submit it again in Settings > Templates.', 404, 132001);
            }
            const filled = templateToText(template, components);
            content = filled.text;
            menu = filled.options.length ? filled : null;
            await templateTurn();
        } else {
            throw new GraphError('This kind of message is not supported on a linked WhatsApp number.');
        }
        const { message, number } = await send(digits(body.to), content, options).catch((error) => {
            throw new GraphError(error.message, 400, 131026);
        });
        // A new message replaces the menu before it.
        menus.delete(number);
        if (menu) {
            keep(menus, number, { ...menu, at: Date.now() });
        }
        const id = message?.id?._serialized || `sent-${crypto.randomUUID()}`;
        keep(sent, id, number);

        return { messaging_product: 'whatsapp', contacts: [{ input: body.to, wa_id: number }], messages: [{ id }] };
    }

    async function route(request, path, query, readJson) {
        const { state: linkState, me } = state();
        if (linkState !== 'ready') {
            throw new GraphError('WhatsApp is not linked. Link it in the panel first.', 503, 131000);
        }
        const phone = { id: PHONE_ID, display_phone_number: `+${me}`, verified_name: client.info?.pushname || 'WhatsApp', quality_rating: 'GREEN' };
        const key = `${request.method} ${path}`;
        switch (key) {
            case `GET /${PHONE_ID}`: return phone;
            case `GET /${ACCOUNT_ID}/phone_numbers`: return { data: [phone] };
            case `GET /${ACCOUNT_ID}/subscribed_apps`: return { data: [{ whatsapp_business_api_data: { id: ACCOUNT_ID, name: 'Linked WhatsApp' } }] };
            case `GET /${ACCOUNT_ID}/message_templates`: return { data: readTemplates() };
            case `POST /${ACCOUNT_ID}/message_templates`: return createTemplate(await readJson(request));
            case `DELETE /${ACCOUNT_ID}/message_templates`: return deleteTemplate(query);
            case `POST /${PHONE_ID}/register`:
            case `POST /${ACCOUNT_ID}/subscribed_apps`: return { success: true };
            case `POST /${PHONE_ID}/messages`: return sendMessage(await readJson(request));
        }
        if (request.method === 'POST' && /^\/\d+$/.test(path)) {
            return editTemplate(path.slice(1), await readJson(request));
        }
        const file = request.method === 'GET' && path.match(/^\/(files\/)?m([\w-]+)$/);
        if (!file) {
            throw new GraphError('This is not available on a linked WhatsApp number.', 404);
        }
        const message = await findMessage(Buffer.from(file[2], 'base64url').toString());
        const size = Number(message._data?.size) || 0;
        if (!file[1]) {
            return { id: `m${file[2]}`, url: `http://${request.headers.host}/graph/files/m${file[2]}`, mime_type: message._data?.mimetype, file_size: size };
        }
        const download = size <= MAX_FILE_BYTES ? await message.downloadMedia().catch(() => null) : null;
        if (!download) {
            throw new GraphError('This file is no longer available on WhatsApp.', 404);
        }

        return { mimetype: download.mimetype, bytes: Buffer.from(download.data, 'base64') };
    }

    /** Handles a /graph/... request. */
    async function handle(request, response, readJson) {
        const json = (status, body) => {
            response.writeHead(status, { 'Content-Type': 'application/json' });
            response.end(JSON.stringify(body));
        };
        const given = Buffer.from(String(request.headers.authorization || ''));
        const expected = Buffer.from(`Bearer ${token}`);
        if (given.length !== expected.length || !crypto.timingSafeEqual(given, expected)) {
            return json(401, { error: { message: 'Invalid access token.', type: 'OAuthException', code: 190 } });
        }
        try {
            const [path, query] = request.url.slice('/graph'.length).split('?');
            const result = await route(request, path, new URLSearchParams(query), readJson);
            if (!result.bytes) {
                return json(200, result);
            }
            response.writeHead(200, { 'Content-Type': result.mimetype, 'Content-Length': result.bytes.length });
            response.end(result.bytes);
        } catch (error) {
            const known = error instanceof GraphError;
            json(known ? error.status : 500, { error: { message: error.message, type: 'GatewayException', code: known ? error.code : 131000 } });
        }
    }

    const safely = (handler) => (...args) => Promise.resolve(handler(...args)).catch((error) => console.error('CRM bridge:', error.message));

    return { handle, hasMenu, forgetMenu: (number) => menus.delete(digits(number)), onMessage: safely(onMessage), onReaction: safely(onReaction), onAck };
}

module.exports = { createCrm, derive, PHONE_ID, ACCOUNT_ID };
