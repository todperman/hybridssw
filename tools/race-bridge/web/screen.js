// จอผลสดในสนาม หน้าตาและวิธีใช้เดียวกับจอบนเว็บ (resources/views/livewire/race/live-screen.blade.php)
// ทีละประเภท คนเปิดจอเลือกเอง: แตะแถบบน กดเลข 1–9 หรือลูกศรซ้ายขวา กด F เต็มจอ
const { esc, clock, time, ask, draw, follow } = Live;
const root = document.getElementById('screen');
let data = null;
let category = Number(new URLSearchParams(location.search).get('category')) || null;

const ICONS = {
    'ski-erg': '<path d="M24 9v9"/><path d="M14 18h20"/><path d="M18 18v9M30 18v9"/><path d="M14.5 27h7M26.5 27h7"/><path d="M24 30v8"/><path d="M20.5 34.5 24 38l3.5-3.5"/>',
    'sled-push': '<path d="M8 36h20l5-5"/><path d="M13 36v-9M23 36v-9"/><path d="M11 27h14v-6H11z"/><path d="M35 20l5 5-5 5"/>',
    'sled-pull': '<path d="M40 36H20l-5-5"/><path d="M35 36v-9M25 36v-9"/><path d="M23 27h14v-6H23z"/><path d="M18 24c-4 0-6 3-10 3"/><path d="M13 22l-5 5 5 5"/>',
    burpee: '<path d="M8 39h32"/><path d="M10 35h8"/><circle cx="9" cy="32" r="2"/><path d="M13 31Q24 12 35 31" stroke-dasharray="3 3"/><path d="M31.5 27.5 35 31l3.5-3.5"/><path d="M31 35h7"/>',
    row: '<path d="M8 36h32"/><circle cx="14" cy="25" r="6"/><path d="M20 25h8"/><path d="M28 21v8"/><path d="M30 36v-4h8v4"/>',
    'farmers-carry': '<path d="M9 21a4 4 0 0 1 8 0"/><path d="M31 21a4 4 0 0 1 8 0"/><path d="M8 21h10v13H8zM30 21h10v13H30z"/><path d="M21 30h1M24.5 33h1M21 36h1"/>',
    'sandbag-lunge': '<path d="M14 11h20a3 3 0 0 1 3 3v6a3 3 0 0 1-3 3H14a3 3 0 0 1-3-3v-6a3 3 0 0 1 3-3z"/><path d="M17 11V8.5M31 11V8.5"/><path d="M24 25v6"/><path d="M20.5 27.5 24 31l3.5-3.5"/><path d="M13 36h6M29 36h6"/><path d="M9 40h30"/>',
    'wall-ball': '<path d="M39 8v32"/><circle cx="33" cy="14" r="4"/><circle cx="14" cy="32" r="6"/><path d="M18 27c5-7 8-9 11-10" stroke-dasharray="3 3"/><path d="M8 40h24"/>',
    kettlebell: '<path d="M19.5 21v-2.5a4.5 4.5 0 0 1 9 0V21"/><path d="M16 21h16c3.2 3.9 5 8.9 5 13.8 0 1.2-1 2.2-2.2 2.2H13.2c-1.2 0-2.2-1-2.2-2.2 0-4.9 1.8-9.9 5-13.8z"/>',
};

const icon = (s) => `<span title="${esc(s.name)}"><svg class="ls-icon" viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${ICONS[s.icon] || ICONS.kettlebell}</svg></span>`;

/** ทีมคู่ขึ้นสองคนคู่กัน คนที่ยังไม่มีรูปใช้อักษรแรกของชื่อ ทั้งใบไม่มีรูปเลยใช้เลข BIB */
function media(e) {
    const has = e.photos.some((p) => p.src);
    const people = has ? e.photos : e.photos.slice(0, 1);
    const inside = has || !e.bib
        ? people.map((p) => (p.src ? `<img src="${esc(p.src)}" alt="${esc(p.name)}" decoding="async">` : `<span class="ls-initial" aria-hidden="true">${esc(p.initial)}</span>`)).join('')
        : `<span class="ls-initial is-bib" aria-hidden="true">${esc(e.bib)}</span>`;
    return `<div class="ls-media${has && e.photos.length > 1 ? ' is-pair' : ''}">${inside}</div>`;
}

const rail = (r) => `<span class="ls-rail" role="img" aria-label="ผ่านแล้ว ${r.stations.filter((s) => s === 'done').length} จาก ${r.stations.length} สถานี">${r.stations.map((s) => `<i class="is-${s}"></i>`).join('')}</span>`;
const people = (e, full = false) => `${e.bib ? `<b>BIB ${esc(e.bib)}</b>` : ''} ${esc((full ? e.people_full : e.people) || '')}`;
const spent = (r) => (r.status === 'finished' ? `<span class="ls-clock">${clock(r.total_ms)}</span>` : r.status === 'running' && r.start_ms !== null ? `<span class="ls-clock is-running" data-start="${r.start_ms}">${clock(Live.now() - r.start_ms)}</span>` : '');
const note = (r) => esc(r.gap_ms ? '+' + clock(r.gap_ms) : r.label);

function categories() {
    return data.race.categories.filter((c) => c.active);
}

/** เปิดจอโดยยังไม่ได้เลือก: ประเภทที่เพิ่งมีคนผ่านประตู ไม่มีก็ประเภทแรก */
function current() {
    const list = categories();
    const recent = data.latest.map((p) => data.rows.find((r) => r.entry === p.entry)?.category).find((id) => list.some((c) => c.id === id));
    const found = list.find((c) => c.id === category) || list.find((c) => c.id === recent) || list[0];
    if (found) category = found.id;
    return found;
}

function render() {
    if (!data.race) {
        return draw(root, `<div class="ls-wait"><h1>รอรายชื่อจากเว็บ</h1><p>${esc(data.web.error || 'กำลังดึงข้อมูลครั้งแรก')}</p><p><a href="/status">ดูหน้าตรวจระบบ</a></p></div>`);
    }

    document.title = 'จอผลสดในสนาม ' + data.race.title;
    const c = current();
    const rows = data.rows.filter((r) => r.category === c?.id);
    const count = (...s) => rows.filter((r) => s.includes(r.status)).length;
    const podium = rows.filter((r) => r.rank !== null).slice(0, 3);
    const rest = rows.slice(podium.length);
    const seen = new Set();
    const latest = data.latest.filter((p) => rows.some((r) => r.entry === p.entry) && !seen.has(p.entry) && seen.add(p.entry)).slice(0, 4);
    const entry = (id) => data.entries[id];
    const counts = podium.length
        ? [[count('running'), 'กำลังแข่ง'], [count('finished'), 'เข้าเส้นชัย'], count('not_started') && [count('not_started'), 'ยังไม่ออกตัว'], count('dnf', 'dsq', 'dns') && [count('dnf', 'dsq', 'dns'), 'ไม่จบ']].filter(Boolean)
        : [[rows.length, c?.team ? 'ทีม' : 'คน']];

    const head = `
        <header class="ls-head">
            <a href="/status" class="ls-brand" title="ตรวจระบบ"><img src="/brand-light.png" alt="Hybrid SSW"><span>${esc(data.race.title)}</span></a>
            <div class="ls-tabs scroll-quiet" role="tablist" aria-label="ประเภทการแข่งขัน">${categories().map((x) => `
                <button type="button" role="tab" data-key="c${x.id}" data-category="${x.id}" aria-selected="${x.id === c?.id}" class="ls-tab">${esc(x.name)}${data.rows.some((r) => r.category === x.id && r.status === 'running') ? '<span class="ls-tab-dot"><span class="sr-only">กำลังแข่ง</span></span>' : ''}</button>`).join('')}
            </div>
            <div class="ls-state">
                <span class="ls-stale monitor-state is-soon">ขาดการเชื่อมต่อในสนาม แสดงผลล่าสุดที่ได้รับ</span>
                ${data.web.online ? '' : '<span class="monitor-state is-soon">เน็ตหลุด จอนี้ยังสด</span>'}
                ${data.race.rehearsing ? '<span class="monitor-state is-soon">กำลังซ้อม</span>' : data.race.final ? '<span class="monitor-state is-closed">ผลทางการ</span>' : data.has_data ? '<span class="ls-live"><span class="monitor-live-dot" aria-hidden="true"></span>ผลสด</span>' : ''}
                <span class="ls-now" data-now></span>
                <button type="button" data-full class="ls-full" title="เต็มจอ (กด F)"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 3H5a2 2 0 0 0-2 2v3M21 8V5a2 2 0 0 0-2-2h-3M3 16v3a2 2 0 0 0 2 2h3M16 21h3a2 2 0 0 0 2-2v-3"/></svg><span class="sr-only">เต็มจอ</span></button>
            </div>
        </header>
        <div class="ls-title">
            <h1>${esc(c?.name || 'ผลสด')}</h1>
            <p class="ls-window">${c?.window ? `ปล่อยตัว ${esc(c.window)} น.` : ''}</p>
            <dl class="ls-counts">${counts.map(([n, label]) => `<div><dd>${n}</dd><dt>${label}</dt></div>`).join('')}</dl>
        </div>`;

    const hero = (r, i) => {
        const e = entry(r.entry);
        return `<li data-key="p${r.entry}" data-flip="${r.entry}" class="ls-hero${i ? '' : ' is-first'}">${media(e)}<span class="ls-hero-rank">${r.rank}</span>
            <div class="ls-hero-text"><div class="grow"><p class="ls-hero-name">${esc(e.name)}</p><p class="ls-hero-people">${people(e, !i)}</p></div>
            <p class="ls-hero-time">${spent(r)}<span class="ls-note${r.status === 'finished' ? ' is-finish' : ''}">${note(r)}</span></p></div>${rail(r)}</li>`;
    };

    const line = (r) => {
        const e = entry(r.entry);
        return `<li data-key="s${r.entry}" data-flip="${r.entry}" class="ls-row${r.rank === null ? ' is-waiting' : ''}"><span class="ls-rank">${r.rank ?? ''}</span>${media(e)}
            <span class="ls-who"><span class="ls-name">${esc(e.name)}</span><span class="ls-people">${people(e)}</span></span>${rail(r)}
            <span class="ls-time">${spent(r)}<span class="ls-note">${note(r)}</span></span></li>`;
    };

    const body = podium.length ? `
        <main data-key="board${c.id}" class="ls-body${rest.length ? '' : ' is-podium-only'}">
            <ol class="ls-podium" data-count="${podium.length}" aria-label="3 อันดับแรก">${podium.map(hero).join('')}</ol>
            ${rest.length ? `<section class="ls-list" aria-label="อันดับที่เหลือ">
                <div class="ls-row ls-list-head" aria-hidden="true"><span></span><span></span><span></span><span class="ls-rail is-icons">${data.race.stations.map(icon).join('')}</span><span></span></div>
                <ol class="ls-scroll scroll-quiet" tabindex="0">${rest.map(line).join('')}</ol></section>` : ''}
        </main>
        ${latest.length ? `<section data-key="feed" class="ls-feed" aria-labelledby="ls-feed"><h2 id="ls-feed">ผ่านประตูล่าสุด</h2><ol>${latest.map((p) => `
            <li data-key="f${p.entry}-${p.code}" class="ls-pass">${media(entry(p.entry))}<span class="grow"><span class="ls-pass-name">${esc(entry(p.entry).name)}</span>
            <span class="ls-pass-place${p.code === 'FINISH' ? ' is-finish' : ''}"><span>${esc(p.label)}</span><time>${time(p.at_ms)}</time></span></span></li>`).join('')}</ol></section>` : ''}` : `
        <main data-key="roster${c?.id}" class="ls-roster scroll-quiet" tabindex="0">${rest.map((r) => {
            const e = entry(r.entry);
            return `<article data-key="r${r.entry}" class="ls-tile">${media(e)}<p class="ls-name">${esc(e.name)}</p><p class="ls-people">${r.status !== 'not_started' || r.waiting ? `${e.bib ? `<b>BIB ${esc(e.bib)}</b>` : ''} ${esc(r.label)}` : people(e)}</p></article>`;
        }).join('') || '<p class="ls-empty">ยังไม่มีผู้แข่งที่ชำระแล้วในประเภทนี้</p>'}</main>`;

    const before = new Map([...root.querySelectorAll('[data-flip]')].map((el) => [el.dataset.flip, el.getBoundingClientRect()]));
    draw(root, `<div class="ls${c?.team ? ' is-team' : ''}">${head}${body}</div>`);
    slide(before);
}

/** เลื่อนแถวไปตำแหน่งใหม่เมื่ออันดับเปลี่ยน */
function slide(before) {
    if (matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    root.querySelectorAll('[data-flip]').forEach((el) => {
        const from = before.get(el.dataset.flip);
        const to = el.getBoundingClientRect();
        const [x, y] = from ? [from.left - to.left, from.top - to.top] : [0, 0];
        if (Math.abs(x) + Math.abs(y) > 2) el.animate([{ transform: `translate(${x}px, ${y}px)` }, { transform: 'none' }], { duration: 650, easing: 'cubic-bezier(0.16, 1, 0.3, 1)' });
    });
}

function choose(id) {
    category = id;
    history.replaceState(null, '', '?category=' + id);
    render();
    const tab = root.querySelector('[data-category][aria-selected=true]');
    const bar = tab?.parentElement;
    if (bar) bar.scrollLeft = tab.offsetLeft - bar.offsetLeft - (bar.clientWidth - tab.offsetWidth) / 2;
}

const full = () => (document.fullscreenElement ? document.exitFullscreen() : document.documentElement.requestFullscreen?.());

root.addEventListener('click', (e) => {
    const tab = e.target.closest('[data-category]');
    if (tab) choose(Number(tab.dataset.category));
    else if (e.target.closest('[data-full]')) full();
});

addEventListener('keydown', (e) => {
    if (e.metaKey || e.ctrlKey || e.altKey || !data?.race) return;
    if (e.key.toLowerCase() === 'f') return full();
    const list = categories();
    const at = list.findIndex((c) => c.id === category);
    const next = /^[1-9]$/.test(e.key) ? Number(e.key) - 1 : e.key === 'ArrowRight' ? (at + 1) % list.length : e.key === 'ArrowLeft' ? (at - 1 + list.length) % list.length : -1;
    if (list[next]) {
        e.preventDefault();
        choose(list[next].id);
    }
});

let idle;
const wake = () => {
    document.body.classList.remove('is-idle');
    clearTimeout(idle);
    idle = setTimeout(() => document.body.classList.add('is-idle'), 4000);
};
addEventListener('mousemove', wake);
wake();

follow(async () => {
    data = (await ask('/api/screen')).data;
    render();
}, (gone) => document.body.classList.toggle('is-stale', gone));
