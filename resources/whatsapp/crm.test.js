// Run with: node --test resources/whatsapp/crm.test.js (tests/Feature/CrmServerTest.php does).
const test = require('node:test');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { createCrm, derive, PHONE_ID, ACCOUNT_ID } = require('./crm.js');

const SECRET = 's'.repeat(48);

function setup() {
    const events = [];
    const sends = [];
    const stored = new Map();
    const link = { state: 'ready', me: '15550000000' };
    const crm = createCrm({
        client: { info: { pushname: 'Shop' }, getMessageById: async (id) => stored.get(id) ?? null },
        MessageMedia: class { constructor(mimetype, data, filename) { Object.assign(this, { mimetype, data, filename }); } },
        secret: SECRET,
        webhookUrl: 'http://crm/webhook',
        state: () => link,
        numberOf: async (id) => (id.endsWith('@lid') ? '15551112222' : id.split('@')[0]),
        send: async (to, content, options) => {
            if (to === '1999') {
                throw new Error('This number is not on WhatsApp.');
            }
            sends.push({ to, content, options });
            return { message: { id: { _serialized: `true_${to}@c.us_${sends.length}` } }, number: to };
        },
        fetch: async (url, options = {}) => {
            if (url !== 'http://crm/webhook') {
                return new Response('file', { headers: { 'content-type': 'application/pdf' } });
            }
            assert.equal(options.headers['X-Hub-Signature-256'], 'sha256=' + crypto.createHmac('sha256', derive(SECRET, 'crm-webhook')).update(options.body).digest('hex'));
            const [change] = JSON.parse(options.body).entry[0].changes;
            events.push(change.field === 'messages' ? change.value : change);
            return new Response('{}');
        },
        ackDelay: 0,
        templateDelay: 30,
        templatesFile: path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'crm-')), 'templates.json'),
    });
    const call = async (method, path, body, token = derive(SECRET, 'crm-token')) => {
        const result = {};
        const response = { writeHead: (status, headers) => Object.assign(result, { status, headers }), end: (data) => { result.body = data; } };
        await crm.handle({ method, url: `/graph${path}`, headers: { authorization: `Bearer ${token}`, host: 'gateway:3000' } }, response, async () => body);
        return { ...result, json: Buffer.isBuffer(result.body) ? null : JSON.parse(result.body) };
    };
    const incoming = (extra) => ({ id: { _serialized: 'false_x_1' }, from: '15551112222@c.us', fromMe: false, type: 'chat', body: 'hi', timestamp: 1700000000, _data: { notifyName: 'Ada' }, ...extra });
    return { crm, call, incoming, events, sends, stored, link };
}

test('rejects a wrong token and an unlinked number', async () => {
    const { call, link } = setup();
    assert.equal((await call('GET', `/${PHONE_ID}`, null, SECRET)).status, 401);
    assert.equal((await call('GET', `/${PHONE_ID}?fields=id`)).json.id, PHONE_ID);
    assert.equal((await call('GET', `/${ACCOUNT_ID}/phone_numbers`)).json.data[0].id, PHONE_ID);
    link.state = 'qr';
    assert.equal((await call('GET', `/${PHONE_ID}`)).status, 503);
});

test('sends texts, replies and files, and reports delivery only for its own messages', async () => {
    const { crm, call, sends, events } = setup();
    const { json } = await call('POST', `/${PHONE_ID}/messages`, { to: '+1 555 111 2222', type: 'text', text: { body: 'Hello' }, context: { message_id: 'q' } });
    assert.deepEqual(sends[0], { to: '15551112222', content: 'Hello', options: { quotedMessageId: 'q' } });
    await call('POST', `/${PHONE_ID}/messages`, { to: '15551112222', type: 'document', document: { link: 'https://crm/a%20b.pdf', caption: 'Bill' } });
    assert.equal(sends[1].content.filename, 'a b.pdf');
    assert.equal(sends[1].options.sendMediaAsDocument, true);

    crm.onAck({ id: { _serialized: json.messages[0].id } }, 2);
    crm.onAck({ id: { _serialized: 'true_private_1' } }, 2);
    await new Promise((resolve) => setTimeout(resolve, 20));
    assert.equal(events.length, 1);
    assert.equal(events[0].statuses[0].status, 'delivered');
});

test('explains what cannot be sent', async () => {
    const { call } = setup();
    const send = (body) => call('POST', `/${PHONE_ID}/messages`, body);
    assert.match((await send({ to: '1', type: 'template', template: {} })).json.error.message, /does not exist/);
    assert.equal((await send({ to: '1999', type: 'text', text: { body: 'x' } })).json.error.code, 131026);
});

test('turns buttons into numbered options and the answer back into a tap', async () => {
    const { crm, call, incoming, sends, events } = setup();
    const buttons = [{ reply: { id: 'a', title: 'Yes' } }, { reply: { id: 'b', title: 'No' } }];
    await call('POST', `/${PHONE_ID}/messages`, { to: '15551112222', type: 'interactive', interactive: { type: 'button', body: { text: 'Sure?' }, action: { buttons } } });
    assert.equal(sends[0].content, 'Sure?\n\n1️⃣ Yes\n2️⃣ No\n\n_Reply with a number_');
    assert.equal(crm.hasMenu('15551112222'), true);
    await crm.onMessage(incoming({ body: '1' }), true);
    assert.deepEqual([events[0].messages[0].text.body, events.shift().messages[0].answered_elsewhere], ['1', true]);
    assert.equal(crm.hasMenu('15551112222'), true);
    await crm.onMessage(incoming({ body: ' 2 ' }));
    assert.equal(crm.hasMenu('15551112222'), false);
    await crm.onMessage(incoming({ body: '2' }));
    assert.deepEqual(events[0].messages[0].interactive, { type: 'button_reply', button_reply: { id: 'b', title: 'No' } });
    assert.equal(events[1].messages[0].text.body, '2');
});

test('forwards people only, never groups, status or own messages', async () => {
    const { crm, incoming, events } = setup();
    await crm.onMessage(incoming({ from: '1-2@g.us' }));
    await crm.onMessage(incoming({ from: 'status@broadcast' }));
    await crm.onMessage(incoming({ from: '1@newsletter' }));
    await crm.onMessage(incoming({ fromMe: true }));
    assert.equal(events.length, 0);
    await crm.onMessage(incoming({ from: '999@lid' }));
    assert.equal(events[0].messages[0].from, '15551112222');
    assert.equal(events[0].contacts[0].profile.name, 'Ada');
});

test('downloads a received file only when the CRM asks for it', async () => {
    const { crm, call, incoming, events, stored } = setup();
    let downloads = 0;
    const photo = incoming({ type: 'image', hasMedia: true, body: 'cap', _data: { mimetype: 'image/png', size: 3 }, downloadMedia: async () => { downloads++; return { mimetype: 'image/png', data: Buffer.from('png').toString('base64') }; } });
    stored.set('false_x_1', photo);
    await crm.onMessage(photo);
    const { id, caption } = events[0].messages[0].image;
    assert.equal(caption, 'cap');
    const info = (await call('GET', `/${id}`)).json;
    assert.equal(info.file_size, 3);
    assert.equal(downloads, 0);
    const file = await call('GET', new URL(info.url).pathname.slice('/graph'.length));
    assert.equal(file.body.toString(), 'png');
    assert.equal((await call('GET', '/m' + Buffer.from('gone').toString('base64url'))).status, 404);
});

test('keeps templates and sends them filled in, one after the other', async () => {
    const { call, sends, events } = setup();
    const components = [
        { type: 'HEADER', format: 'TEXT', text: 'Quote ready' },
        { type: 'BODY', text: 'Hi {{1}}, total {{2}}.' },
        { type: 'FOOTER', text: 'Shop' },
        { type: 'BUTTONS', buttons: [{ type: 'QUICK_REPLY', text: 'Accept' }, { type: 'URL', text: 'Open', url: 'https://x.test/{{1}}' }] },
    ];
    const create = (extra) => call('POST', `/${ACCOUNT_ID}/message_templates`, { name: 'quote', language: 'en_US', category: 'UTILITY', components, ...extra });
    const { id, status } = (await create()).json;
    assert.equal(status, 'APPROVED');
    assert.equal((await create()).status, 400);
    assert.equal((await create({ name: 'photo', components: [{ type: 'HEADER', format: 'IMAGE' }, components[1]] })).status, 400);
    assert.equal((await call('GET', `/${ACCOUNT_ID}/message_templates?limit=100`)).json.data[0].id, id);

    const send = (values) => call('POST', `/${PHONE_ID}/messages`, { to: '15551112222', type: 'template', template: { name: 'quote', language: { code: 'en_US' }, components: [
        { type: 'body', parameters: values.map((text) => ({ type: 'text', text })) },
        { type: 'button', sub_type: 'url', index: '1', parameters: [{ type: 'text', text: 'q7' }] },
    ] } });
    assert.equal((await send(['Ada'])).json.error.code, 132000);
    const started = Date.now();
    await Promise.all([send(['Ada', '$& 5']), send(['Bob', '6'])]);
    assert.ok(Date.now() - started >= 25);
    assert.equal(sends[0].content, '*Quote ready*\n\nHi Ada, total $& 5.\n\nOpen: https://x.test/q7\n\n1️⃣ Accept\n\n_Shop_');

    await call('POST', `/${id}`, { components: [{ type: 'BODY', text: 'New' }] });
    await new Promise((resolve) => setTimeout(resolve, 20));
    assert.equal(events.at(-1).field, 'message_template_status_update');
    assert.equal(events.at(-1).value.message_template_id, id);
    await call('DELETE', `/${ACCOUNT_ID}/message_templates?name=quote&hsm_id=${id}`);
    assert.deepEqual((await call('GET', `/${ACCOUNT_ID}/message_templates`)).json.data, []);
});
