import { Call, Events } from '/wails/runtime.js';

const app = (method, ...args) => Call.ByName(`main.App.${method}`, ...args);
const $ = (id) => document.getElementById(id);
const show = (id, on) => { $(id).hidden = !on; };

let games = '';

function fail(e) {
    $('error').textContent = e?.message ?? String(e);
    show('error', true);
}

/** Runs an action of the app, then draws what it has now: not what was clicked. */
async function run(method, ...args) {
    show('error', false);
    try {
        await app(method, ...args);
    } catch (e) {
        fail(e);
    }
    await app('View').then(draw).catch(fail);
}

/** The words all come from the app (internal/engine/status.go). */
function draw(v) {
    show('user', v.connected);
    $('name').textContent = v.user;
    show('site', v.site !== '');
    $('site').textContent = `Test build for ${v.site}`;

    show('message', v.message !== '');
    $('message').textContent = v.message;
    $('message').classList.toggle('attention', v.attention);
    show('code', v.code !== '');
    $('code').textContent = v.code;

    show('connecting', v.linking);
    $('reopen').disabled = v.code === '';
    show('connect', !v.connected && !v.linking);
    show('download', v.update);
    show('actions', v.connected);
    $('upload').disabled = v.busy;

    $('autostart').checked = v.autostart;
    $('reload').checked = v.onReload;
    $('sync').checked = v.sync;
    $('wow').textContent = v.wowDir || 'not found';
    $('version').textContent = v.version;

    // Only when something changed: a redraw would close an open account list.
    const now = JSON.stringify(v.games);
    if (now !== games) {
        games = now;
        $('games').replaceChildren(...v.games.map(row));
    }
    document.body.hidden = false;
}

function row(game) {
    const div = document.createElement('div');
    const name = document.createElement('dt');
    name.textContent = game.label;
    const text = document.createElement('dd');
    text.textContent = game.text;
    text.classList.toggle('bad', game.bad);
    div.append(name, text);
    if (game.note !== '') {
        const note = document.createElement('dd');
        note.className = 'note';
        note.textContent = game.note;
        div.append(note);
    }

    if (game.accounts.length > 0) {
        const select = document.createElement('select');
        select.setAttribute('aria-label', `${game.label} account`);
        select.append(new Option('Account played last', ''), ...game.accounts.map((a) => new Option(a.name, a.key)));
        select.value = game.account;
        select.addEventListener('change', () => run('SetAccount', game.game, select.value));
        const dd = document.createElement('dd');
        dd.append(select);
        div.append(dd);
    }
    return div;
}

for (const [id, method] of Object.entries({
    connect: 'Connect',
    cancel: 'CancelConnect',
    reopen: 'OpenLink',
    disconnect: 'Disconnect',
    upload: 'UploadNow',
    ledger: 'OpenLedger',
    download: 'OpenDownload',
    choose: 'ChooseWowDir',
    log: 'OpenLog',
})) {
    $(id).addEventListener('click', () => run(method));
}
$('autostart').addEventListener('change', (e) => run('SetAutostart', e.target.checked));
$('reload').addEventListener('change', (e) => run('SetOnReload', e.target.checked));
$('sync').addEventListener('change', (e) => run('SetSync', e.target.checked));

Events.On('status', (e) => draw(e.data));
await app('View').then(draw).catch((e) => {
    document.body.hidden = false;
    fail(e);
});
