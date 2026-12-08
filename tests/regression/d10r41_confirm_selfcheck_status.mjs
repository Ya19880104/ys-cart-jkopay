/**
 * D10 R4.1（主控裁定 (1)）：後台「測試連線」結果後面附扣款前確認網址的自我檢查結果。
 * 離線驗證：假的 DOM 與 fetch，只驗文字、樣式 class 與節點；不連網路。
 */
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const source = fs.readFileSync(path.join(root, 'assets/js/admin/jkopay-test-connection.js'), 'utf8');
const FALLBACK = '扣款前確認網址自我檢查未通過，街口付款可能全部失敗。';
const CLASSES = {
    warn: { kh: 'alert alert-warning d-block mt-2 mb-0', legacy: 'ysca-notice ysca-notice--warning ysca-notice--compact' },
    note: { kh: 'd-block mt-2 text-body-secondary', legacy: 'ysca-notice ysca-notice--info ysca-notice--compact' }
};
let pass = 0;
let fail = 0;
function check(label, ok) {
    if (ok) { pass++; process.stdout.write(`[PASS] ${label}\n`); }
    else { fail++; process.stdout.write(`[FAIL] ${label}\n`); }
}
check('script still has no inline style, literal color or HTML insertion', !/\binnerHTML\b|\.style\b|style\s*=|#[0-9a-f]{3,8}\b/i.test(source));

/** 依序按幾次「測試連線」，每次回一個 reply；回每次按完後狀態區的節點快照。 */
async function run(kh, replies) {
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
    let index = 0;
    const context = {
        document: {
            getElementById(id) { return id === 'ys-ec-jkopay-test-connection' ? btn : status; },
            createElement(tag) { if (tag !== 'span') { throw new Error('Only text spans are allowed'); } return new Element(tag); }
        },
        window: { wpApiSettings: { nonce: 'primary-nonce' }, ysJkopayTestConnection: { nonce: 'fallback-nonce', endpoint: 'https://fixture.invalid/wp-json/ys-ecommerce-headless/v1/admin/jkopay/test-connection' } },
        fetch() {
            const reply = replies[index++];
            if (reply.network) { return Promise.reject(new Error('network')); }
            return Promise.resolve({ ok: true, status: 200, json() { return Promise.resolve(reply.data); } });
        }
    };
    vm.runInNewContext(source, context, { timeout: 1000 });
    const snapshots = [];
    for (let i = 0; i < replies.length; i++) {
        btn.listeners.click();
        for (let t = 0; t < 4; t++) { await new Promise(resolve => setImmediate(resolve)); }
        snapshots.push({
            disabled: btn.disabled,
            nodes: status.children.map(c => ({ tag: c.tag, cls: c.className, text: c.textContent, nested: c.children.length }))
        });
    }
    return snapshots;
}

const PASS_DATA = { success: true, auth_ok: true, rt_ms: 5, test_mode: false };
const cases = [
    { id: 'pass-ok', data: { ...PASS_DATA, confirm_check: { ok: true, reason: 'ok', message: '自我檢查正常' } }, head: ['success', '連線正常', '5ms, PROD'], tail: { kind: 'note', text: '自我檢查正常' } },
    { id: 'pass-disabled', data: { ...PASS_DATA, confirm_check: { ok: true, reason: 'disabled', message: '已關閉，略過' } }, head: ['success', '連線正常', '5ms, PROD'], tail: { kind: 'note', text: '已關閉，略過' } },
    { id: 'pass-warn', data: { ...PASS_DATA, confirm_check: { ok: false, reason: 'http_status', message: '<img src=x onerror=1> 回 HTTP 401' } }, head: ['success', '連線正常', '5ms, PROD'], tail: { kind: 'warn', text: '<img src=x onerror=1> 回 HTTP 401' } },
    { id: 'auth-fail-warn', data: { auth_ok: false, http_status: 403, response_code: 'X', confirm_check: { ok: false, message: '警示' } }, head: ['danger', '認證失敗', 'HTTP 403, code: X'], tail: { kind: 'warn', text: '警示' } },
    { id: 'exception-warn', data: { error: 'exception', message: 'E', confirm_check: { ok: false, message: '警示' } }, head: ['danger', '測試發生例外', 'E'], tail: { kind: 'warn', text: '警示' } },
    { id: 'incomplete-warn', data: { error: 'incomplete_config', missing: ['api_key'], confirm_check: { ok: false, message: '警示' } }, head: ['danger', '設定不完整', '缺：api_key'], tail: { kind: 'warn', text: '警示' } },
    { id: 'warn-no-message', data: { ...PASS_DATA, confirm_check: { ok: false } }, head: ['success', '連線正常', '5ms, PROD'], tail: { kind: 'warn', text: FALLBACK } },
    { id: 'warn-empty-message', data: { ...PASS_DATA, confirm_check: { ok: false, message: '' } }, head: ['success', '連線正常', '5ms, PROD'], tail: { kind: 'warn', text: FALLBACK } },
    { id: 'warn-number-message', data: { ...PASS_DATA, confirm_check: { ok: false, message: 123 } }, head: ['success', '連線正常', '5ms, PROD'], tail: { kind: 'warn', text: FALLBACK } },
    { id: 'ok-string-true', data: { ...PASS_DATA, confirm_check: { ok: 'true', message: '字串不算通過' } }, head: ['success', '連線正常', '5ms, PROD'], tail: { kind: 'warn', text: '字串不算通過' } },
    { id: 'ok-no-message', data: { ...PASS_DATA, confirm_check: { ok: true } }, head: ['success', '連線正常', '5ms, PROD'], tail: null },
    { id: 'absent', data: { ...PASS_DATA }, head: ['success', '連線正常', '5ms, PROD'], tail: null },
    { id: 'null', data: { ...PASS_DATA, confirm_check: null }, head: ['success', '連線正常', '5ms, PROD'], tail: null },
    { id: 'string', data: { ...PASS_DATA, confirm_check: 'warning' }, head: ['success', '連線正常', '5ms, PROD'], tail: null },
    { id: 'number', data: { ...PASS_DATA, confirm_check: 5 }, head: ['success', '連線正常', '5ms, PROD'], tail: null },
    { id: 'array', data: { ...PASS_DATA, confirm_check: [{ ok: false, message: '警示' }] }, head: ['success', '連線正常', '5ms, PROD'], tail: null }
];

function headMatches(kh, nodes, [tone, title, detail]) {
    const prefix = kh ? '' : (tone === 'success' ? '✓ ' : '✗ ');
    const primary = kh ? `text-${tone}-emphasis fw-semibold` : `ysca-badge ysca-badge--${tone}`;
    return nodes.length >= 2 && nodes[0].text === prefix + title && nodes[0].cls === primary
        && nodes[1].text === ' (' + detail + ')' && nodes[1].cls === (kh ? 'text-body-secondary' : 'ysca-field__hint');
}

for (const kh of [false, true]) {
    const page = kh ? 'kh' : 'legacy';
    for (const scenario of cases) {
        const label = `${page} ${scenario.id}`;
        try {
            const [snap] = await run(kh, [{ data: scenario.data }]);
            check(`${label} test result keeps its two spans`, headMatches(kh, snap.nodes, scenario.head));
            if (scenario.tail) {
                const third = snap.nodes[2] || {};
                check(`${label} self-check line is one text span after the result`, snap.nodes.length === 3 && third.tag === 'span' && third.nested === 0);
                check(`${label} self-check text is literal`, third.text === scenario.tail.text);
                check(`${label} self-check style is ${scenario.tail.kind}`, third.cls === CLASSES[scenario.tail.kind][page]);
            } else {
                check(`${label} no self-check line`, snap.nodes.length === 2);
            }
            check(`${label} button re-enabled`, !snap.disabled);
        } catch (e) { check(`${label} runtime: ${e.message}`, false); }
    }
    try {
        const snaps = await run(kh, [{ data: { ...PASS_DATA, confirm_check: { ok: false, message: '警示' } } }, { data: { ...PASS_DATA } }]);
        check(`${page} next click clears the previous self-check warning`, snaps[0].nodes.length === 3 && snaps[1].nodes.length === 2 && snaps[1].nodes.every(n => n.cls !== CLASSES.warn[page]));
        const net = await run(kh, [{ data: { ...PASS_DATA, confirm_check: { ok: false, message: '警示' } } }, { network: true }]);
        check(`${page} network failure after a warning shows only the network error`, net[1].nodes.length === 2 && net[1].nodes[0].text === (kh ? '' : '✗ ') + '網路錯誤');
    } catch (e) { check(`${page} sequence runtime: ${e.message}`, false); }
}
process.stdout.write(`JKOPAY_CONFIRM_SELFCHECK_STATUS PASS=${pass} FAIL=${fail}\n`);
process.exitCode = fail ? 1 : 0;
