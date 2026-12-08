/** 離線狀態驗證：假的 DOM 與 fetch，只驗文字、樣式及原請求資料。 */
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const source = fs.readFileSync(path.join(root, 'assets/js/admin/jkopay-test-connection.js'), 'utf8');
let pass = 0;
let fail = 0;
function check(label, ok) {
    if (ok) { pass++; process.stdout.write(`[PASS] ${label}\n`); }
    else { fail++; process.stdout.write(`[FAIL] ${label}\n`); }
}
check('script has no inline style, literal color or HTML insertion', !/\binnerHTML\b|\.style\b|style\s*=|#[0-9a-f]{3,8}\b/i.test(source));

async function run(kh, scenario, hidden = '') {
    const calls = [];
    class Element {
        constructor(tag) { this.tag = tag; this.children = []; this.listeners = {}; this.disabled = false; this.className = ''; this.text = ''; }
        get textContent() { return this.text + this.children.map(c => c.textContent).join(''); }
        set textContent(value) { this.text = String(value); this.children = []; }
        set innerHTML(value) { throw new Error('HTML insertion refused'); }
        get style() { throw new Error('Inline style refused'); }
        get firstChild() { return this.children[0] || null; }
        appendChild(child) { this.children.push(child); return child; }
        removeChild(child) { const i = this.children.indexOf(child); if (i < 0) { throw new Error('Unknown child'); } this.children.splice(i, 1); }
        closest(selector) { if (selector !== '.ysca-kh') { throw new Error('Unexpected selector'); } return kh ? {} : null; }
        addEventListener(event, callback) { this.listeners[event] = callback; }
    }
    const btn = new Element('button');
    const status = new Element('span');
    const doc = {
        getElementById(id) { return id === 'ys-ec-jkopay-test-connection' ? (hidden === 'button' ? null : btn) : (hidden === 'status' ? null : status); },
        createElement(tag) { if (tag !== 'span') { throw new Error('Only text spans are allowed'); } return new Element(tag); }
    };
    const win = {
        wpApiSettings: scenario.nonce === 'none' || scenario.nonce === 'fallback' ? undefined : { nonce: 'primary-nonce' },
        ysJkopayTestConnection: { nonce: scenario.nonce === 'none' ? '' : 'fallback-nonce', endpoint: 'https://fixture.invalid/sub/wp-json/ys-ecommerce-headless/v1/admin/jkopay/test-connection' }
    };
    const context = {
        document: doc,
        window: win,
        fetch(endpoint, options) {
            calls.push({ endpoint, options });
            if (scenario.network) { return Promise.reject(new Error('<img src=x> network')); }
            return Promise.resolve({ ok: !scenario.httpFail, status: scenario.status || 200, json() { return scenario.parseFail ? Promise.reject(new Error('bad JSON')) : Promise.resolve(scenario.data); } });
        }
    };
    vm.runInNewContext(source, context, { timeout: 1000 });
    if (hidden) { return { btn, status, calls }; }
    btn.listeners.click();
    const pending = { disabled: btn.disabled, text: status.textContent, primaryClass: status.children[0]?.className };
    for (let i = 0; i < 4; i++) { await new Promise(resolve => setImmediate(resolve)); }
    return { btn, status, calls, pending };
}

const cases = [
    { id: 'success-prod', data: { success: true, auth_ok: true, rt_ms: 7, test_mode: false }, tone: 'success', title: '連線正常', detail: '7ms, PROD' },
    { id: 'success-test', data: { success: true, auth_ok: true, rt_ms: 0, test_mode: true }, tone: 'success', title: '連線正常', detail: '0ms, TEST' },
    { id: 'missing-config', data: { error: 'incomplete_config', missing: ['<img src=x onerror=1>'] }, tone: 'danger', title: '設定不完整', detail: '缺：<img src=x onerror=1>' },
    { id: 'exception', data: { error: 'exception', message: '<script>alert(1)</script>' }, tone: 'danger', title: '測試發生例外', detail: '<script>alert(1)</script>' },
    { id: 'auth-fail', data: { auth_ok: false, http_status: 403, response_code: '<bad>' }, httpFail: true, status: 403, tone: 'danger', title: '認證失敗', detail: 'HTTP 403, code: <bad>' },
    { id: 'network-fail', network: true, tone: 'danger', title: '網路錯誤', detail: '<img src=x> network' },
    { id: 'invalid-json', parseFail: true, tone: 'danger', title: '網路錯誤', detail: 'bad JSON' },
    { id: 'no-nonce', nonce: 'none', tone: 'danger', title: '無法取得 nonce', detail: '請重新整理頁面再試' },
    { id: 'fallback-nonce', nonce: 'fallback', data: { success: true, auth_ok: true, rt_ms: 11, test_mode: false }, tone: 'success', title: '連線正常', detail: '11ms, PROD' }
];
for (const kh of [false, true]) {
    for (const scenario of cases) {
        const label = `${kh ? 'kh' : 'legacy'} ${scenario.id}`;
        try {
            const r = await run(kh, scenario);
            const prefix = !kh ? (scenario.tone === 'success' ? '\u2713 ' : '\u2717 ') : '';
            check(`${label} result text and details`, r.status.textContent === prefix + scenario.title + ' (' + scenario.detail + ')');
            const primaryClass = kh ? `text-${scenario.tone}-emphasis fw-semibold` : `ysca-badge ysca-badge--${scenario.tone}`;
            check(`${label} semantic primary and detail classes`, r.status.children[0].className === primaryClass && r.status.children[1].className === (kh ? 'text-body-secondary' : 'ysca-field__hint'));
            check(`${label} only text span nodes`, r.status.children.length === 2 && r.status.children.every(n => n.tag === 'span' && n.children.length === 0));
            check(`${label} button re-enabled`, !r.btn.disabled);
            check(`${label} Khamba text matches the template without tick glyphs`, !kh || !/[\u2713\u2717]/u.test(r.status.textContent));
            if (scenario.nonce === 'none') { check(`${label} refuses fetch without nonce`, r.calls.length === 0); }
            else {
                check(`${label} pending state is visible and disabled`, r.pending.disabled && r.pending.text === '測試中...' && r.pending.primaryClass === (kh ? 'text-body-secondary' : 'ysca-field__hint'));
                const request = r.calls[0];
                check(`${label} one request to the unchanged localized endpoint`, r.calls.length === 1 && request.endpoint === 'https://fixture.invalid/sub/wp-json/ys-ecommerce-headless/v1/admin/jkopay/test-connection');
                check(`${label} nonce credentials method and body remain intact`, request.options.method === 'POST' && request.options.credentials === 'same-origin' && request.options.body === '{}' && request.options.headers['X-WP-Nonce'] === (scenario.nonce === 'fallback' ? 'fallback-nonce' : 'primary-nonce') && request.options.headers['Content-Type'] === 'application/json' && request.options.headers.Accept === 'application/json');
            }
        } catch (e) { check(`${label} runtime: ${e.message}`, false); }
    }
    for (const hidden of ['button', 'status']) {
        const r = await run(kh, cases[0], hidden);
        check(`${kh ? 'kh' : 'legacy'} missing ${hidden} refuses registration and fetch`, !r.btn.listeners.click && r.calls.length === 0);
    }
}
process.stdout.write(`JKOPAY_STATUS PASS=${pass} FAIL=${fail}\n`);
process.exitCode = fail ? 1 : 0;
