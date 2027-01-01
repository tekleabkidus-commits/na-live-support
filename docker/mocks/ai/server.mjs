// mock-ai — deterministic AI-provider stub (Session 0).
// Purpose: CI and local dev NEVER call a real model provider. This stub
// returns canned completions keyed on a stable FNV-1a hash of the prompt, so
// the same prompt ALWAYS yields the same completion (golden-test friendly)
// and different prompts yield distinguishable ones. No randomness, no clock.
//   POST /complete {"prompt": "..."} → {"completion","prompt_hash"}
//   POST /v1/chat/completions with a picture → what a receipt reader answers (ADR 0088)
//   POST /v1/audio/transcriptions, a form with a file → the words of a voice message
//   GET /_recorded, DELETE /_recorded as in the other mocks.
import { createServer } from 'node:http';

const PORT = Number(process.env.PORT ?? 8083);
let recorded = [];

const fnv1a = (str) => {
    let h = 0x811c9dc5;
    for (let i = 0; i < str.length; i++) {
        h ^= str.charCodeAt(i);
        h = Math.imul(h, 0x01000193) >>> 0;
    }
    return h.toString(16).padStart(8, '0');
};

const json = (res, status, body) => {
    res.writeHead(status, { 'content-type': 'application/json' });
    res.end(JSON.stringify(body));
};

const readBytes = (req) =>
    new Promise((resolve) => {
        const chunks = [];
        req.on('data', (c) => chunks.push(c));
        req.on('end', () => resolve(Buffer.concat(chunks)));
    });
const readBody = async (req) => (await readBytes(req)).toString('utf8');

createServer(async (req, res) => {
    const url = new URL(req.url, `http://localhost:${PORT}`);

    if (req.method === 'GET' && url.pathname === '/healthz') {
        return json(res, 200, { ok: true, service: 'mock-ai' });
    }
    if (req.method === 'GET' && url.pathname === '/_recorded') {
        return json(res, 200, { calls: recorded });
    }
    if (req.method === 'DELETE' && url.pathname === '/_recorded') {
        recorded = [];
        return json(res, 200, { ok: true });
    }
    if (req.method === 'POST' && url.pathname === '/complete') {
        const body = JSON.parse(await readBody(req));
        const prompt = String(body.prompt ?? '');
        const hash = fnv1a(prompt);
        const completion = `[mock-ai completion ${hash}]`;
        recorded.push({ prompt, hash });
        return json(res, 200, { completion, prompt_hash: hash });
    }

    if (req.method === 'POST' && url.pathname === '/v1/chat/completions') {
        const body = JSON.parse(await readBody(req));
        const parts = body.messages?.at(-1)?.content;
        const picture = Array.isArray(parts) ? parts.find((p) => p.type === 'image_url')?.image_url?.url : undefined;
        const bytes = Buffer.from(String(picture ?? '').split('base64,')[1] ?? '', 'base64');
        if (bytes[0] !== 0xff || bytes[1] !== 0xd8) {
            return json(res, 400, { error: { message: 'mock-ai: no JPEG in the last message' } });
        }
        recorded.push({ model: body.model, picture_bytes: bytes.length });
        const field = (value) => ({ value, confidence: 0.95 });
        const content = JSON.stringify({ receipt: true, amount: field('2,500'), currency: field('ETB'), reference: field('MOCK-88412'), timestamp: null, method: field('telebirr') });
        return json(res, 200, { choices: [{ message: { role: 'assistant', content }, finish_reason: 'stop' }], usage: { prompt_tokens: 900, completion_tokens: 60 } });
    }
    if (req.method === 'POST' && url.pathname === '/v1/audio/transcriptions') {
        const type = String(req.headers['content-type'] ?? '');
        const form = (await readBytes(req)).toString('latin1');
        if (!type.startsWith('multipart/form-data') || !/name="file"; filename="voice\.[a-z0-9]+"/.test(form) || !form.includes('name="model"')) {
            return json(res, 400, { error: { message: 'mock-ai: not a form with a file and a model' } });
        }
        recorded.push({ sound_bytes: form.length });
        return json(res, 200, { text: '[FIXTURE] where is my deposit' });
    }

    return json(res, 404, { ok: false, error: 'mock-ai: unknown route' });
}).listen(PORT, () => console.log(`mock-ai listening on :${PORT}`));
