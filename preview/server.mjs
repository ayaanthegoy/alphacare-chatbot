// Local test server for the Alpha Care chat window.
// Serves preview.html with the plugin's real chat.js / chat.css, and answers /chat with Claude
// using the same system prompt (includes/knowledge.php) and request settings as the WordPress plugin.
// Run: node server.mjs   then open http://localhost:8766
import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const PLUGIN = path.join(HERE, '..', 'alphacare-chat');
const PORT = 8766;
const MODEL = process.env.MODEL || 'claude-haiku-5-5';
const FALLBACK = "Sorry, I can't answer right now. Please message us on WhatsApp at +971 58 551 3329 or use the Contact us page, and the team will help you.";
const REFUSAL = "I can't help with that. I can answer questions about Alpha Care's printers, photocopiers, rentals, IT services and digital services.";

// API key: ANTHROPIC_API_KEY, else preview/.env.
function findKey() {
  if (process.env.ANTHROPIC_API_KEY) return process.env.ANTHROPIC_API_KEY.trim();
  for (const file of [path.join(HERE, '.env')]) {
    try {
      const m = fs.readFileSync(file, 'utf8').match(/^ANTHROPIC_API_KEY=(.*)$/m);
      if (m && m[1].trim()) return m[1].trim();
    } catch { /* not there */ }
  }
  return '';
}
const KEY = findKey();

// The system prompt, read from the plugin on every request so edits to knowledge.php show up straight away.
function systemPrompt() {
  const php = fs.readFileSync(path.join(PLUGIN, 'includes', 'knowledge.php'), 'utf8');
  const grab = (n) => php.match(new RegExp(`const ${n} = <<<'TXT'\\r?\\n([\\s\\S]*?)\\r?\\nTXT;`))[1];
  return grab('ACCHAT_RULES') + '\n\nCOMPANY INFORMATION\n' + grab('ACCHAT_FACTS');
}

// Same checks as acchat_clean_messages() in the plugin.
function cleanMessages(raw) {
  if (!Array.isArray(raw)) return [];
  let clean = [];
  for (const item of raw) {
    if (!item || typeof item.content !== 'string' || (item.role !== 'user' && item.role !== 'assistant')) continue;
    const text = Array.from(item.content.trim()).slice(0, item.role === 'user' ? 1000 : 4000).join('');
    if (!text) continue;
    const last = clean[clean.length - 1];
    if (last && last.role === item.role) last.content += `\n\n${text}`;
    else clean.push({ role: item.role, content: text });
  }
  clean = clean.slice(-12);
  while (clean.length && clean[0].role !== 'user') clean.shift();
  return clean.length && clean[clean.length - 1].role === 'user' ? clean : [];
}

let spent = 0, count = 0;
async function askClaude(messages) {
  const res = await fetch('https://api.anthropic.com/v1/messages', {
    method: 'POST',
    headers: { 'x-api-key': KEY, 'anthropic-version': '2026-10-21', 'content-type': 'application/json' },
    body: JSON.stringify({
      model: MODEL, max_tokens: 16000, output_config: { effort: 'low' },
      system: [{ type: 'text', text: systemPrompt(), cache_control: { type: 'ephemeral' } }],
      messages,
    }),
    signal: AbortSignal.timeout(45000),
  });
  const data = await res.json().catch(() => null);
  if (res.status !== 200 || !data) throw new Error(`API error ${res.status}: ${data?.error?.message || 'no details'}`);
  const u = data.usage || {};
  const cost = ((u.input_tokens || 0) * 0.10 + (u.output_tokens || 0) * 0.50 + (u.cache_read_input_tokens || 0) * 0.01 + (u.cache_creation_input_tokens || 0) * 0.125) / 1e6;
  spent += cost; count += 1;
  console.log(`  reply: ${u.output_tokens} output tokens, cache read ${u.cache_read_input_tokens || 0}, ~$${cost.toFixed(5)} (session total ${count} messages, ~$${spent.toFixed(4)})`);
  if (data.stop_reason === 'refusal') return REFUSAL;
  const text = (data.content || []).filter((b) => b.type === 'text').map((b) => b.text).join('').trim();
  if (!text) throw new Error(`empty reply (stop_reason=${data.stop_reason})`);
  return text;
}

function send(res, status, type, body) {
  res.writeHead(status, { 'Content-Type': type, 'Cache-Control': 'no-store' });
  res.end(body);
}

const FILES = {
  '/': [path.join(HERE, 'preview.html'), 'text/html; charset=utf-8'],
  '/alphacare-chat/assets/chat.js': [path.join(PLUGIN, 'assets', 'chat.js'), 'text/javascript; charset=utf-8'],
  '/alphacare-chat/assets/chat.css': [path.join(PLUGIN, 'assets', 'chat.css'), 'text/css; charset=utf-8'],
};

http.createServer(async (req, res) => {
  const url = new URL(req.url, 'http://localhost');
  if (url.pathname === '/chat' && req.method === 'POST') {
    let body = '';
    for await (const chunk of req) { body += chunk; if (body.length > 65536) return send(res, 413, 'application/json', '{"reply":"Please send a shorter message."}'); }
    let messages = [];
    try { messages = cleanMessages(JSON.parse(body).messages); } catch { /* bad JSON */ }
    if (!messages.length) return send(res, 400, 'application/json', JSON.stringify({ reply: 'Please type a question and try again.' }));
    console.log(`Visitor: ${messages[messages.length - 1].content.slice(0, 120)}`);
    try {
      return send(res, 200, 'application/json', JSON.stringify({ reply: await askClaude(messages) }));
    } catch (error) {
      console.error('  ' + error.message);
      return send(res, 502, 'application/json', JSON.stringify({ reply: FALLBACK }));
    }
  }
  // preview.html refers to the plugin files as ../alphacare-chat/...; the browser resolves that to /alphacare-chat/...
  const file = FILES[url.pathname];
  if (!file || req.method !== 'GET') return send(res, 404, 'text/plain', 'Not found');
  fs.readFile(file[0], (err, data) => (err ? send(res, 500, 'text/plain', 'Error') : send(res, 200, file[1], data)));
}).listen(PORT, '127.0.0.1', () => {
  console.log(`Alpha Care chat test: http://localhost:${PORT}  (model ${MODEL}, ${KEY ? 'API key found' : 'NO API KEY'})`);
});
