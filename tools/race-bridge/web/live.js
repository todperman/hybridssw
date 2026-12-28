// ส่วนที่ทุกหน้าในสนามใช้ร่วมกัน: รับข้อมูลทันทีที่เปลี่ยน แก้เฉพาะส่วนที่ต่าง และนาฬิกาของคนที่กำลังแข่ง
const Live = (() => {
    let ahead = -Infinity;

    const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const pad = (n) => String(n).padStart(2, '0');

    /** เวลาแบบผลแข่ง: 1:05:32 หรือ 58:12 */
    const clock = (ms) => {
        const s = Math.max(0, Math.floor(ms / 1000));
        const h = Math.floor(s / 3600);
        const m = Math.floor((s % 3600) / 60);
        return h ? `${h}:${pad(m)}:${pad(s % 60)}` : `${m}:${pad(s % 60)}`;
    };

    const time = (ms, seconds = true) => new Date(ms).toLocaleTimeString('en-GB', seconds ? {} : { hour: '2-digit', minute: '2-digit' });

    /** เวลาของเครื่องส่งข้อมูลตอนนี้ คำตอบมาถึงช้ากว่าจริงเสมอ จึงใช้ค่าต่างที่มากที่สุด นาฬิกาไม่มีวันถอยหลัง */
    const now = () => performance.now() + ahead;

    setInterval(() => {
        if (ahead === -Infinity) return;
        document.querySelectorAll('[data-start]').forEach((el) => {
            const text = clock(now() - Number(el.dataset.start));
            if (el.textContent !== text) el.textContent = text;
        });
        document.querySelectorAll('[data-now]').forEach((el) => {
            const text = time(now(), false);
            if (el.textContent !== text) el.textContent = text;
        });
    }, 100);

    async function ask(path, body) {
        const reply = await fetch(path, body ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) } : { cache: 'no-store' });
        const data = await reply.json();
        if (data.now_ms) ahead = Math.max(ahead, data.now_ms - performance.now());
        return { ok: reply.ok, status: reply.status, data };
    }

    /** ทำให้ from เหมือน to โดยคงของเดิมไว้ รูปจึงไม่กะพริบและช่องที่กำลังพิมพ์ไม่หาย */
    function morph(from, to) {
        if (from.nodeType !== to.nodeType || from.nodeName !== to.nodeName) return from.replaceWith(to);
        if (from.nodeType !== 1) {
            if (from.nodeValue !== to.nodeValue) from.nodeValue = to.nodeValue;
            return;
        }
        for (const { name } of [...from.attributes]) if (!to.hasAttribute(name)) from.removeAttribute(name);
        const sameClock = from.dataset.start && from.dataset.start === to.dataset.start;
        for (const { name, value } of to.attributes) if (from.getAttribute(name) !== value) from.setAttribute(name, value);
        if (sameClock || from.hasAttribute('data-now')) return;
        children(from, to);
    }

    function children(from, to) {
        const keyed = new Map([...from.children].filter((el) => el.dataset.key).map((el) => [el.dataset.key, el]));
        let at = from.firstChild;
        for (const next of [...to.childNodes]) {
            const old = next.dataset?.key ? keyed.get(next.dataset.key) : at && !at.dataset?.key ? at : null;
            if (!old) {
                from.insertBefore(next, at);
                continue;
            }
            if (old === at) at = at.nextSibling;
            else from.insertBefore(old, at);
            morph(old, next);
        }
        while (at) {
            const rest = at.nextSibling;
            at.remove();
            at = rest;
        }
    }

    function draw(root, html) {
        const next = document.createElement(root.nodeName);
        next.innerHTML = html;
        children(root, next);
    }

    /** เรียก load ทันทีที่เครื่องส่งข้อมูลบอกว่ามีอะไรเปลี่ยน ต่อไม่ได้บอก lost แล้วลองใหม่เอง */
    function follow(load, lost) {
        let busy = false, again = false, missed = 0;

        const run = async () => {
            if (busy) return void (again = true);
            busy = true;
            try {
                await load();
                missed = 0;
                lost(false);
            } catch (error) {
                console.error(error);
                if (++missed > 1) lost(true);
            }
            busy = false;
            if (again) {
                again = false;
                run();
            }
        };

        const open = () => {
            const source = new EventSource('/events');
            source.onmessage = run;
            source.onerror = () => {
                if (source.readyState === EventSource.CLOSED) setTimeout(open, 2000);
                run();
            };
        };

        open();
        // เผื่อช่องแจ้งหลุดเงียบ ๆ
        setInterval(run, 10000);
        return run;
    }

    return { esc, clock, time, now, ask, draw, follow };
})();
