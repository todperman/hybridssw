// หน้าตรวจระบบ: แตะการ์ดแล้วดูทันทีว่าเครื่องอ่านเห็นไหม เป็นของใคร นับที่จุดไหน และขึ้นเว็บหรือยัง
const { esc, time, ask, draw, follow } = Live;
const page = document.getElementById('page');
const known = new Set();
let first = true;

const ICON = {
    ok: '<path d="M20 6 9 17l-5-5"/>',
    bad: '<path d="M12 9v4M12 17h.01M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/>',
    off: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
};
const badge = (tone, text) => `<span class="state is-${tone}"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${ICON[tone]}</svg>${esc(text)}</span>`;

function render(d, lost) {
    const reads = d.reads.map((r) => {
        const id = `${r.reader}-${r.minor}-${r.at_ms}`;
        const fresh = !first && !known.has(id);
        known.add(id);
        return `<tr data-key="${esc(id)}" class="${fresh ? 'is-new' : ''}"><td class="num">${time(r.at_ms)}</td><td class="num"><b>${esc(r.minor ?? '–')}</b></td>
            <td>${r.who ? `${esc(r.who)}${r.bib ? ` <span class="muted">BIB ${esc(r.bib)}</span>` : ''}` : r.bib ? `BIB ${esc(r.bib)}` : '<span class="muted">การ์ดยังไม่ลงทะเบียน</span>'}</td>
            <td>${esc(r.reader ?? '')} ${r.point ? esc(r.point) : '<span class="muted">ยังไม่จับคู่จุด</span>'}</td><td class="num">${r.rssi ?? ''}</td>
            <td>${r.sent ? badge('ok', r.counted ? 'ขึ้นเว็บแล้ว' : 'ขึ้นเว็บแล้ว ไม่นับในผล') : badge('off', 'รอส่ง')}</td></tr>`;
    }).join('');

    draw(page, `
        <h1>ตรวจระบบ</h1>
        <p class="lead"><span>${esc(d.race ?? 'ยังไม่ได้รายชื่อจากเว็บ')}</span><span>${esc(d.version)}</span></p>
        <div class="stack">${lost ? '<div data-key="lost" class="desk-notice is-critical">ติดต่อเครื่องส่งข้อมูลไม่ได้ ข้อมูลด้านล่างเป็นชุดล่าสุดที่ได้รับ</div>' : ''}</div>
        <div class="check">
            <section><h2>การอ่านล่าสุด</h2>
                <div class="desk-list scroll-x">${reads ? `<table class="reads"><thead><tr><th>เวลา</th><th>การ์ด</th><th>ของใคร</th><th>เครื่องอ่านและจุด</th><th>สัญญาณ</th><th>สถานะ</th></tr></thead><tbody>${reads}</tbody></table>` : '<p class="muted" style="padding:32px 16px;text-align:center">ยังไม่มีการอ่าน แตะการ์ดที่เครื่องอ่าน รายการจะขึ้นที่นี่ทันที</p>'}</div>
            </section>
            <div class="check">
                <section><h2>การเชื่อมต่อ</h2><ul class="desk-list">${d.links.filter((l) => l.used).map((l) => `<li data-key="${esc(l.name)}"><div class="desk-row"><span class="grow">${esc(l.name)}<span class="cut sub">${esc(l.detail)}</span>${l.error ? `<span class="sub" style="display:block;color:#9b2c12">${esc(l.error)}</span>` : ''}</span>${l.error ? badge('bad', 'มีปัญหา') : badge('ok', 'ใช้ได้')}</div></li>`).join('')}</ul></section>
                <section><h2>เครื่องอ่าน</h2><ul class="desk-list">${d.readers.map((r) => `<li data-key="r${esc(r.code)}"><div class="desk-row"><span class="bib">${esc(r.code)}</span><span class="grow">${r.point ? esc(r.point) : '<span class="muted">ยังไม่จับคู่จุด</span>'}<span class="cut sub">${r.seen_ms ? `เห็นล่าสุด ${time(r.seen_ms)}` : 'ยังไม่เคยเห็น'}</span></span>${r.online ? badge('ok', 'ออนไลน์') : r.online === null ? badge('off', 'ยังไม่ทราบ') : badge('bad', 'ไม่ตอบ')}</div></li>`).join('') || '<li class="muted small" style="padding:24px 16px">ยังไม่เห็นเครื่องอ่าน</li>'}</ul></section>
                <section><h2>เปิดจากเครื่องอื่นในวง LAN</h2>${d.addresses.map((a) => `<p><a class="address" href="${esc(a)}/">${esc(a)}</a></p>`).join('')}
                    ${d.pin ? `<p class="small" style="margin-top:8px">PIN ลงทะเบียนการ์ด <b class="num" style="font-size:20px">${esc(d.pin)}</b></p>` : ''}</section>
            </div>
        </div>`);
    first = false;
}

let last = null;
const load = async () => {
    last = (await ask('/api/status')).data;
    render(last, false);
};
const run = follow(load, (gone) => gone && last && render(last, true));
setInterval(run, 3000);
