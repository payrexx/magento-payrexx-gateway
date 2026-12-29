/**
 * The settings are filled in and saved only with a message of the login window opened by the connect button.
 * Runs the real script of the template with jQuery and window stubs, no dependencies.
 *
 * Run:
 *   node tests/connectPayrexxTest.js
 */
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const read = (file) => fs.readFileSync(path.join(__dirname, '..', file), 'utf8');
const source = read('view/adminhtml/templates/system/config/connect_platform_button.phtml')
    .match(/<script[^>]*>([\s\S]*?)<\/script>/)[1];
const platforms = [...read('Model/Config/Source/Platform.php')
    .match(/function toOptionArray[\s\S]*?\];/)[0].matchAll(/'([^']+)' =>/g)].map((m) => m[1]);
const field = (name) => `[name="groups[payrexx][groups][credentials][fields][${name}][value]"]`;
const PLATFORM = field('platform');

function setup(platform = 'payrexx.com') {
    const state = { saved: [], fields: { [PLATFORM]: platform }, message: '' };
    let onClick;
    let onMessage;
    const $ = (selector) => {
        if (typeof selector === 'function') { selector(); return undefined; }
        const key = selector.replace(/^input/, '');
        return {
            val: (value) => (value === undefined ? state.fields[key] : (state.fields[key] = value)),
            on: (type, handler) => { onClick = handler; },
            html: (value) => { state.message = value; },
            click: () => state.saved.push([PLATFORM, field('instance_name'), field('api_secret')].map((f) => state.fields[f]).join(' ')),
        };
    };
    vm.runInNewContext(source, {
        URL,
        require: (modules, callback) => callback($, (text) => text),
        setInterval: (check) => { state.tick = check; },
        clearInterval: () => {},
        window: {
            screenLeft: 0, screenTop: 0, innerWidth: 1000, innerHeight: 1000,
            addEventListener: (type, handler) => { onMessage = handler; },
            open: (url) => { state.url = url; return state.popup; },
        },
    });
    state.connect = () => { state.popup = { closed: false }; onClick(); return state.popup; };
    state.post = (origin, from, data = { instance: { name: 'shop', apikey: 'key' } }) => onMessage({ origin, source: from, data });
    return state;
}

let passed = 0;
let failed = 0;
function test(name, expected, fn) {
    let actual;
    try { actual = JSON.stringify(fn()); } catch (e) { actual = e.message; }
    if (actual === JSON.stringify(expected)) { passed++; console.log(`  PASS  ${name}`); return; }
    failed++;
    console.log(`  FAIL  ${name}\n        -> expected ${JSON.stringify(expected)}, got ${actual}`);
}

const saved = ['payrexx.com shop key'];
test('platforms are read from the plugin', true, () => platforms.includes('payrexx.com'));
for (const platform of platforms) {
    test(`login window of ${platform} is saved`, [`${platform} shop key`], () => {
        const s = setup(platform); const popup = s.connect();
        s.post(new URL(s.url).origin, popup);
        return s.saved;
    });
}
test('message without a started connect is ignored', [], () => {
    const s = setup();
    s.post('https://login.payrexx.com', {});
    s.post('https://login.payrexx.com', null);
    return s.saved;
});
test('message of another window is ignored and shows nothing', [[], ''], () => {
    const s = setup(); s.connect();
    s.post('https://login.payrexx.com', {});
    return [s.saved, s.message];
});
for (const origin of ['https://example.test', 'http://login.payrexx.com', 'https://login.payrexx.com.example.test', 'https://login.ideal-pay.ch', 'null']) {
    test(`message from ${origin} is ignored`, [], () => {
        const s = setup(); s.post(origin, s.connect());
        return s.saved;
    });
}
test('an ignored message does not end the connect', saved, () => {
    const s = setup(); const popup = s.connect();
    s.post('https://example.test', {});
    s.post('https://login.payrexx.com', popup);
    return s.saved;
});
test('platform changed after opening: saved with the platform of the login', saved, () => {
    const s = setup(); const popup = s.connect(); s.fields[PLATFORM] = 'ideal-pay.ch';
    s.post('https://login.payrexx.com', popup);
    return s.saved;
});
test('message right after the window closed is saved', saved, () => {
    const s = setup(); const popup = s.connect(); popup.closed = true; s.tick();
    s.post('https://login.payrexx.com', popup);
    return s.saved;
});
test('login window without credentials: error shown, nothing saved', [[], true], () => {
    const s = setup(); s.post('https://login.payrexx.com', s.connect(), {});
    return [s.saved, s.message.includes('Credentials could not be imported')];
});

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed > 0 ? 1 : 0);
