// โต๊ะลงทะเบียนการ์ดในสนาม ใช้ได้แม้เน็ตหลุด ขึ้นเว็บเองเมื่อเน็ตกลับมา
// ทำด้วยคีย์บอร์ดอย่างเดียวได้: ค้นหา → เลขการ์ดคนที่ 1 → คนที่ 2 → กลับไปค้นหา
const { esc, time, ask, draw, follow } = Live;
const $ = (id) => document.getElementById(id);
const state = { data: null, login: false, mode: 'give', show: 'missing', search: '', chosen: null, changing: null, notice: null, confirm: null, busy: false, returned: [], lost: false };

const key = (text) => String(text ?? '').trim().toLowerCase();
const bibKey = (text) => (/^\d+$/.test(key(text)) ? String(Number(text)) : key(text));
const full = (e) => e.athletes.every((a) => a.card);
const chosen = () => state.data?.entries?.find((e) => e.reference === state.chosen);
const active = (e) => state.changing ?? e?.athletes.find((a) => !a.card)?.position ?? null;
const names = (e) => e.athletes.map((a) => a.name).join(' & ');
const focus = (selector) => setTimeout(() => { const el = document.querySelector(selector); el?.focus(); el?.select?.(); }, 40);

function matches(term) {
    const q = key(term);
    return state.data.entries.filter((e) => (e.bib && bibKey(e.bib) === bibKey(q)) || key(`${e.reference} ${e.bib ?? ''} ${names(e)} ${e.athletes.map((a) => a.nickname ?? '').join(' ')} ${e.team ?? ''}`).includes(q)
        || e.athletes.some((a) => a.card && !a.card.returned && String(a.card.minor) === q));
}

// ---- วาดหน้า ----

function render() {
    const d = state.data;
    document.querySelectorAll('[data-mode]').forEach((b) => {
        b.classList.toggle('is-active', !state.login && b.dataset.mode === state.mode);
        b.hidden = state.login;
    });
    draw($('notice'), notices());

    if (state.login) {
        draw($('head'), '');
        return draw($('body'), `
            <form class="login" data-form="login" data-key="login">
                <h1>ลงทะเบียนการ์ดในสนาม</h1>
                <label>ชื่อของคุณ<input class="desk-input" name="name" autocomplete="name" maxlength="60" required autofocus></label>
                <label>PIN<input class="desk-input is-number" name="pin" type="password" inputmode="numeric" autocomplete="off" required></label>
                <p class="muted small">PIN อยู่ในหน้าต่างของโปรแกรมบนเครื่องส่งข้อมูล ชื่อใช้บันทึกว่าใครลงทะเบียนการ์ดใบไหน</p>
                <button class="desk-btn is-primary">เข้าใช้งาน</button>
            </form>`);
    }

    if (!d) return;
    if (!d.race) {
        draw($('head'), '<h1>รอรายชื่อจากเว็บ</h1>');
        return draw($('body'), `<p class="muted">${esc(d.web.error || 'กำลังดึงข้อมูลครั้งแรก')}</p>`);
    }

    const people = d.entries.flatMap((e) => e.athletes);
    const out = people.filter((a) => a.card && !a.card.returned);
    draw($('head'), `<h1>${state.mode === 'give' ? 'ลงทะเบียนการ์ดในสนาม' : 'รับการ์ดคืน'}</h1>
        <p class="lead">${state.mode === 'give' ? `<span>ได้การ์ดแล้ว <b class="num">${people.filter((a) => a.card).length}</b> จาก <span class="num">${people.length}</span> คน</span>` : `<span>ยังอยู่กับผู้แข่ง <b class="num">${out.length}</b> ใบ</span>`}
        <span>${esc(d.operator)} <button type="button" class="link" data-do="logout">ออก</button></span></p>`);
    draw($('body'), state.mode === 'give' ? give(d) : back(out));
}

function notices() {
    const list = [];
    const d = state.data;
    if (state.lost) list.push('<div data-key="lost" class="desk-notice is-critical">ติดต่อเครื่องส่งข้อมูลไม่ได้ ตรวจว่าโปรแกรมยังเปิดอยู่และเครื่องนี้อยู่ในวงเดียวกัน</div>');
    if (d?.race && !d.web.online && !state.login) list.push(`<div data-key="offline" class="desk-notice is-warning">ยังส่งขึ้นเว็บไม่ได้ ลงทะเบียนต่อได้ตามปกติ ${d.pending ? `มี ${d.pending} รายการรอส่ง` : 'ระบบจะส่งให้เองเมื่อเน็ตกลับมา'}<br><span class="small">${esc(d.web.error)}</span></div>`);
    for (const i of (!state.login && d?.issues) || []) {
        list.push(`<div data-key="i${esc(i.id)}" class="desk-notice is-warning" role="alert"><b>การ์ด ${i.minor} ${i.action === 'register' ? `ที่ลงให้ ${esc(i.who ?? '')}` : 'ที่รับคืน'} เมื่อ ${time(i.at_ms)} ขึ้นเว็บไม่ได้</b><p>${esc(i.message)}</p>
            <div class="row">${i.confirm ? `<button type="button" class="desk-btn" data-issue="${esc(i.id)}" data-again="1">${esc(i.confirm)}</button>` : ''}<button type="button" class="desk-btn is-quiet" data-issue="${esc(i.id)}">รับทราบ ไม่ทำต่อ</button></div></div>`);
    }
    if (state.confirm) {
        // ยืนยันด้วยการกดปุ่มเท่านั้น กด Enter ซ้ำในช่องเลขไม่ถือว่ายืนยัน
        list.push(`<div data-key="confirm" class="desk-notice is-warning" role="alertdialog" aria-label="ยืนยันการ์ด"><p>${esc(state.confirm.message)}</p>
            <div class="row"><button type="button" class="desk-btn" data-do="no">เลขผิด ใส่ใหม่</button><button type="button" class="desk-btn is-quiet" data-do="yes">${esc(state.confirm.yes)}</button></div></div>`);
    } else if (state.notice) {
        list.push(`<div data-key="notice" class="desk-notice is-${state.notice.tone}">${esc(state.notice.text)}</div>`);
    }
    return list.join('');
}

function give(d) {
    const term = state.search.trim();
    const all = term ? matches(term) : d.entries.filter((e) => state.show === 'all' || full(e) === (state.show === 'done'));
    const missing = d.entries.filter((e) => !full(e)).length;
    const e = chosen();
    const filters = [['missing', `ยังไม่ครบ ${missing}`], ['done', `ครบแล้ว ${d.entries.length - missing}`], ['all', 'ทั้งหมด']];

    const left = `<section aria-label="หาผู้แข่ง">
        <form data-form="search"><label class="sr-only" for="q">พิมพ์ BIB ชื่อ หรือรหัสใบสมัคร</label>
            <input id="q" name="q" type="search" class="desk-input" autocomplete="off" spellcheck="false" placeholder="สแกน QR หรือพิมพ์ BIB ชื่อ" autofocus></form>
        <div class="row" style="margin-top:12px;gap:6px" ${term ? 'hidden' : ''}>${filters.map(([k, label]) => `<button type="button" class="desk-filter${state.show === k ? ' is-active' : ''}" data-show="${k}" aria-pressed="${state.show === k}">${label}</button>`).join('')}</div>
        <ul class="desk-list">${all.slice(0, 40).map((x) => {
            const has = x.athletes.filter((a) => a.card).length;
            return `<li data-key="${esc(x.reference)}"><button type="button" class="desk-row${x.reference === state.chosen ? ' is-active' : ''}" data-entry="${esc(x.reference)}">
                <span class="bib num">${esc(x.bib ?? '–')}</span><span class="grow"><span class="cut">${esc(names(x))}</span><span class="cut sub">${esc([x.category, x.window, x.team].filter(Boolean).join('  '))}</span></span>
                <span class="has num${full(x) ? ' is-full' : ''}">${full(x) ? (x.athletes.every((a) => a.card.returned) ? 'คืนแล้ว' : 'มีการ์ด') : x.athletes.length > 1 ? `${has}/${x.athletes.length} ใบ` : ''}</span></button></li>`;
        }).join('') || `<li class="muted small" style="padding:32px 16px;text-align:center">${term ? `ไม่พบ "${esc(term)}"` : state.show === 'done' ? 'ยังไม่มีใครได้การ์ดครบ' : 'ทุกคนมีการ์ดครบแล้ว'}</li>`}</ul>
        ${all.length > 40 ? `<p class="muted small" style="margin-top:8px">แสดง 40 จาก ${all.length} ใบ พิมพ์ชื่อหรือ BIB เพื่อหาคนที่เหลือ</p>` : ''}</section>`;

    return `<div class="desk-grid${e ? ' has-entry' : ''}">${left}<section aria-label="ใบสมัครที่เลือก">${e ? entry(d, e) : '<div class="desk-empty"><b>เลือกผู้แข่งที่ยืนอยู่หน้าโต๊ะ</b><p class="muted" style="margin-top:8px">พิมพ์ BIB หรือชื่อ แล้วใส่เลขบนการ์ด (Minor) ให้ทีละคน</p></div>'}</section></div>`;
}

// รูปไว้เทียบหน้าคนที่ยืนอยู่ คนที่ไม่ได้ส่งรูปขึ้นอักษรย่อแทน
const photo = (a) => (a.photo ? `<img class="photo" src="${esc(a.photo)}" alt="รูปของ ${esc(a.name)}">` : `<span class="photo" aria-hidden="true">${esc(a.initial ?? '')}</span>`);

function entry(d, e) {
    const now = active(e);
    const near = d.nearby.length ? `<h2 style="margin-top:20px">การ์ดที่วางบนเครื่องอ่านโต๊ะ</h2><div class="row" style="margin-top:8px">${d.nearby.map((n) => {
        const mine = e.athletes.some((a) => a.card && !a.card.returned && a.card.minor === n.minor);
        return `<button type="button" class="desk-card" data-near="${n.minor}" ${now !== null && n.free && !mine ? '' : 'disabled'}><b class="num" style="font-size:20px;line-height:1">${n.minor}</b><span class="small">${mine ? 'ของใบนี้แล้ว' : n.free ? 'แตะเพื่อใช้ใบนี้' : 'มีคนถืออยู่'}</span></button>`;
    }).join('')}</div>` : '';

    return `<button type="button" class="link desk-back" data-do="clear">กลับไปรายการ</button>
        <div class="desk-bib"><div class="desk-bib-band"><span>${esc(d.race.title)}</span><span>${esc(e.category)}</span></div>
            <div class="desk-bib-body"><p class="desk-bib-number">${esc(e.bib ?? '–')}</p><div class="grow"><p class="muted">${esc(e.team ?? '')}</p>
            <p style="font-size:21px;font-weight:600;line-height:1.4">${esc(names(e))}</p><p class="muted small">${esc(e.reference)}${e.bib ? '' : ' ได้ BIB เมื่อการ์ดใบแรกขึ้นเว็บ'}</p></div></div></div>
        ${near}
        <ul class="people">${e.athletes.map((a) => {
            const held = a.card && !a.card.returned;
            const edit = !a.card || state.changing === a.position;
            return `<li data-key="${esc(e.reference)}-${a.position}"><div class="row" style="flex-wrap:nowrap">${photo(a)}<div class="grow"><p class="name">${esc(a.name)}${a.nickname ? ` (${esc(a.nickname)})` : ''}</p>
                <p class="muted small">${a.card ? (held ? esc(a.card.state) + (a.card.waiting ? ' รอส่งขึ้นเว็บ' : '') : `คืนการ์ด ${a.card.minor} แล้ว`) : 'ยังไม่มีการ์ด'}</p></div>${held ? `<p class="card-no num"><span class="sr-only">การ์ด </span>${a.card.minor}</p>` : ''}</div>
                <form data-form="card" data-position="${a.position}" ${edit ? '' : 'hidden'}><label class="sr-only" for="m${a.position}">เลขการ์ดของ ${esc(a.name)}</label>
                    <input id="m${a.position}" name="minor" class="desk-input is-number grow" type="text" inputmode="numeric" pattern="[0-9]*" maxlength="5" autocomplete="off" placeholder="${held ? 'เลขการ์ดใบใหม่' : 'เลขการ์ด (Minor)'}" ${now === a.position ? 'data-card' : ''}>
                    <button class="desk-btn is-primary" ${state.busy ? 'disabled' : ''}>${held ? 'เปลี่ยนการ์ด' : 'ลงทะเบียน'}</button></form>
                ${a.card ? `<button type="button" class="link" data-change="${a.position}">${state.changing === a.position ? 'ไม่เปลี่ยนแล้ว' : held ? 'เปลี่ยนการ์ด' : 'ให้การ์ดอีกใบ'}</button>` : ''}</li>`;
        }).join('')}</ul>
        ${now === null ? `<div class="row" style="margin-top:20px;justify-content:space-between"><p class="muted">${e.athletes.length > 1 ? 'ทั้งทีมมีการ์ดครบแล้ว' : 'มีการ์ดแล้ว'}</p><button type="button" class="desk-btn is-primary" data-do="clear">คนถัดไป</button></div>` : ''}`;
}

function back(out) {
    const holders = state.data.entries.flatMap((e) => e.athletes.filter((a) => a.card && !a.card.returned).map((a) => ({ ...a, bib: e.bib })));
    const list = (title, items) => (items.length ? `<h2 style="margin-top:8px">${title} <span class="muted num" style="font-weight:400">${items.length}</span></h2><ul class="desk-list" style="margin:8px 0 20px;max-height:38vh">${items.map((a) => `<li data-key="o${a.card.minor}-${esc(a.name)}"><div class="desk-row"><span class="bib num">${a.card.minor}</span><span class="grow"><span class="cut">${esc(a.name)}</span><span class="cut sub">${a.bib ? `BIB ${esc(a.bib)} ` : ''}${esc(a.card.state)}</span></span></div></li>`).join('')}</ul>` : '');
    return `<div class="desk-grid return"><section aria-label="รับคืน"><form data-form="return" style="margin-top:0"><label class="sr-only" for="r">เลขการ์ดที่คืน</label>
        <input id="r" name="minor" class="desk-input is-number grow" type="text" inputmode="numeric" pattern="[0-9]*" maxlength="5" autocomplete="off" placeholder="เลขการ์ดที่คืน" autofocus><button class="desk-btn is-primary" ${state.busy ? 'disabled' : ''}>รับคืน</button></form>
        ${state.returned.length ? `<h2 style="margin-top:28px">คืนที่โต๊ะนี้</h2><ul class="desk-list">${state.returned.slice(0, 12).map((r) => `<li><div class="desk-row"><span class="bib num">${r.minor}</span><span class="grow cut">${esc(r.name)}</span><span class="has num">${time(r.at, false)}</span></div></li>`).join('')}</ul>` : ''}</section>
        <section aria-label="ยังไม่คืน">${out.length ? list('เข้าเส้นชัยแล้ว ยังไม่คืน', holders.filter((a) => a.card.done)) + list('ยังอยู่กับผู้แข่ง', holders.filter((a) => !a.card.done)) : '<p class="desk-list muted small" style="padding:32px 16px;text-align:center;margin:0">คืนครบทุกใบแล้ว</p>'}</section></div>`;
}

// ---- ทำรายการ ----

async function card(op, confirmed = false) {
    if (state.busy) return;
    state.busy = true;
    state.notice = state.confirm = null;
    render();
    try {
        const { status, data } = await ask('/api/card', { ...op, confirmed });
        if (status === 401) return void (state.login = true);
        const label = op.action === 'return' ? `รับคืนการ์ด ${op.minor}` : `ลงการ์ด ${op.minor} ให้ ${op.name}`;
        if (data.status === 'confirm') {
            state.confirm = { op, message: data.message, yes: data.confirm };
        } else if (data.status === 'saved' || data.status === 'queued') {
            state.notice = { tone: 'ok', text: data.status === 'saved' ? `${label} แล้ว` : `${label} แล้ว บันทึกไว้ในสนาม จะส่งขึ้นเว็บให้เอง` };
            state.changing = null;
            if (op.action === 'return') state.returned.unshift({ minor: op.minor, name: op.name, at: Live.now() });
            document.querySelectorAll('[name=minor]').forEach((el) => { el.value = ''; });
            await refresh();
        } else {
            state.notice = { tone: 'critical', text: data.message || 'ทำรายการไม่สำเร็จ ลองอีกครั้ง' };
        }
    } catch {
        state.notice = { tone: 'critical', text: 'ติดต่อเครื่องส่งข้อมูลไม่ได้ ยังไม่ได้บันทึก ลองอีกครั้ง' };
    } finally {
        state.busy = false;
        render();
        if (!state.confirm) next();
    }
}

/** เคอร์เซอร์ไปที่ช่องถัดไปที่ต้องพิมพ์ */
function next() {
    if (state.mode === 'return') return focus('#r');
    const e = chosen();
    if (e && active(e) !== null) return focus('[data-card]');
    if (e) state.search = $('q') ? ($('q').value = '') : '';
    render();
    focus('#q');
}

function pick(reference) {
    Object.assign(state, { chosen: reference, changing: null, notice: null, confirm: null });
    render();
    if (reference) focus('[data-card]');
    else focus('#q');
}

const nameOf = (position) => chosen()?.athletes.find((a) => a.position === position)?.name ?? '';
const give1 = (position, minor) => card({ action: 'register', minor, reference: state.chosen, position, name: nameOf(position) });

document.addEventListener('submit', async (event) => {
    event.preventDefault();
    const form = event.target;
    const value = (name) => form.elements[name].value.trim();

    if (form.dataset.form === 'login') {
        const { ok, data } = await ask('/api/login', { name: value('name'), pin: value('pin') }).catch(() => ({ data: { message: 'ติดต่อเครื่องส่งข้อมูลไม่ได้' } }));
        state.notice = ok ? null : { tone: 'critical', text: data.message };
        if (ok) await refresh();
        render();
        if (ok) focus('#q');
    } else if (form.dataset.form === 'search') {
        const found = matches(value('q'));
        const exact = found.find((e) => key(e.reference) === key(value('q'))) ?? found.find((e) => e.bib && bibKey(e.bib) === bibKey(value('q'))) ?? (found.length === 1 ? found[0] : null);
        if (exact) pick(exact.reference);
    } else if (!/^\d{1,5}$/.test(value('minor'))) {
        state.notice = { tone: 'critical', text: 'ใส่เลขการ์ดเป็นตัวเลข' };
        render();
    } else if (form.dataset.form === 'card') {
        give1(Number(form.dataset.position), Number(value('minor')));
    } else if (form.dataset.form === 'return') {
        const minor = Number(value('minor'));
        const holder = state.data.entries.flatMap((e) => e.athletes).find((a) => a.card && !a.card.returned && a.card.minor === minor);
        card({ action: 'return', minor, name: holder?.name ?? '' });
    }
});

document.addEventListener('input', (event) => {
    if (event.target.id !== 'q') return;
    state.search = event.target.value;
    render();
});

document.addEventListener('click', async (event) => {
    const el = event.target.closest('button');
    if (!el) return;
    const d = el.dataset;

    if (d.mode) {
        Object.assign(state, { mode: d.mode, chosen: null, changing: null, notice: null, confirm: null, search: '' });
        render();
        focus(d.mode === 'give' ? '#q' : '#r');
    } else if (d.show) {
        state.show = d.show;
        render();
    } else if (d.entry) {
        pick(d.entry);
    } else if (d.change) {
        state.changing = state.changing === Number(d.change) ? null : Number(d.change);
        render();
        focus('[data-card]');
    } else if (d.near) {
        give1(active(chosen()), Number(d.near));
    } else if (d.issue) {
        el.disabled = true;
        const { data } = await ask('/api/issue', { id: d.issue, again: Boolean(d.again) });
        state.notice = data.status === 'refused' ? { tone: 'critical', text: data.message } : null;
        await refresh();
    } else if (d.do === 'clear') {
        pick(null);
    } else if (d.do === 'no') {
        state.confirm = null;
        render();
        next();
    } else if (d.do === 'yes') {
        card(state.confirm.op, true);
    } else if (d.do === 'logout') {
        await ask('/api/logout', {});
        Object.assign(state, { login: true, data: null, chosen: null });
        render();
    }
});

async function load() {
    const { status, data } = await ask('/api/desk');
    state.login = status === 401;
    if (!state.login) state.data = data;
    render();
}

const refresh = load;
follow(load, (gone) => {
    if (state.lost !== gone) {
        state.lost = gone;
        render();
    }
});
