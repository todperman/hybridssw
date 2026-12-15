import './bootstrap';

/**
 * ปฏิทินเลือกวันของแอป
 *
 * เขียนเองแทน <input type="date"> เพราะป๊อปอัปของ input เป็นของเบราว์เซอร์
 * แต่งด้วย CSS ไม่ได้เลย และหน้าตาต่างกันไปทุกระบบปฏิบัติการ
 *
 * ผูกค่ากับ property ของ Livewire ผ่าน $wire โดยตรง จึงใช้กับหน้าไหนก็ได้
 * แค่ส่งชื่อ property เข้ามา
 */
/**
 * วัดความสูงจริงของแถบเมนูแล้วส่งเข้า --nav-h ให้แถบที่ตรึงด้านล่างใช้อ้างอิง
 *
 * ย้ายมาไว้ที่นี่แทนการเขียนยาว ๆ ใน x-init เพราะ Alpine จะแปลง x-init
 * เป็น "นิพจน์" เมื่อไม่ได้ขึ้นต้นด้วย let/const ตรง ๆ โค้ดที่ขึ้นต้นด้วย
 * คอมเมนต์แล้วค่อยประกาศ const จึงพังด้วย SyntaxError เงียบ ๆ
 */
document.addEventListener('alpine:init', () => {
    window.Alpine.data('appShell', () => ({
        init() {
            const nav = this.$el.querySelector('[data-app-nav]');

            if (! nav) return;

            const sync = () => document.documentElement.style
                .setProperty('--nav-h', nav.offsetHeight + 'px');

            sync();
            new ResizeObserver(sync).observe(nav);
        },
    }));
});

document.addEventListener('alpine:init', () => {
    window.Alpine.data('datePicker', (model, opts = {}) => ({
        open: false,
        cursor: null,

        // ชื่อย่อแบบไทย เรียงจันทร์ก่อนให้ตรงกับแถบเลือกวันด้านบน
        weekdays: ['จ', 'อ', 'พ', 'พฤ', 'ศ', 'ส', 'อา'],
        months: ['มกราคม', 'กุมภาพันธ์', 'มีนาคม', 'เมษายน', 'พฤษภาคม', 'มิถุนายน',
                 'กรกฎาคม', 'สิงหาคม', 'กันยายน', 'ตุลาคม', 'พฤศจิกายน', 'ธันวาคม'],

        // ตัวย่อไทยไม่ใช่การตัดตัวอักษรหน้า จึงต้องมีชุดของตัวเอง
        monthsShort: ['ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.',
                      'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'],

        init() {
            this.cursor = this.startOfMonth(this.toDate(this.value) ?? new Date());

            // ถ้าค่าถูกเปลี่ยนจากที่อื่น เช่นกดปุ่ม "วันนี้" ปฏิทินต้องเลื่อนตาม
            this.$watch('value', (v) => {
                const d = this.toDate(v);
                if (d) this.cursor = this.startOfMonth(d);
            });
        },

        get value() {
            return this.$wire.get(model) ?? '';
        },

        /* ---------- ตัวช่วยเรื่องวันที่ ----------
           ใช้เวลาท้องถิ่นทั้งหมด ถ้าเผลอใช้ toISOString() จะเพี้ยนไปหนึ่งวัน
           เพราะมันแปลงเป็น UTC ก่อน */
        toDate(s) {
            if (!s) return null;
            const [y, m, d] = String(s).split('-').map(Number);
            return (y && m && d) ? new Date(y, m - 1, d) : null;
        },

        toKey(d) {
            const p = (n) => String(n).padStart(2, '0');
            return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`;
        },

        startOfMonth(d) {
            return new Date(d.getFullYear(), d.getMonth(), 1);
        },

        get title() {
            return `${this.months[this.cursor.getMonth()]} ${this.cursor.getFullYear()}`;
        },

        get label() {
            const d = this.toDate(this.value);
            if (!d) return opts.placeholder ?? 'เลือกวันที่';

            return `${this.weekdayFull(d)} ${d.getDate()} ${this.monthsShort[d.getMonth()]} ${d.getFullYear()}`;
        },

        weekdayFull(d) {
            return ['อา', 'จ', 'อ', 'พ', 'พฤ', 'ศ', 'ส'][d.getDay()];
        },

        /** ช่องทั้งหมดของเดือนที่แสดง เติมช่องว่างหน้าแรกให้ตรงคอลัมน์วัน */
        get days() {
            const first = this.cursor;
            const offset = (first.getDay() + 6) % 7; // จันทร์ = 0
            const total = new Date(first.getFullYear(), first.getMonth() + 1, 0).getDate();
            const cells = [];

            for (let i = 0; i < offset; i++) cells.push(null);

            for (let n = 1; n <= total; n++) {
                const d = new Date(first.getFullYear(), first.getMonth(), n);
                const key = this.toKey(d);

                cells.push({
                    key,
                    n,
                    isToday: key === this.toKey(new Date()),
                    isSelected: key === this.value,
                    isPast: key < this.toKey(new Date()),
                    // ต้องแปลงเป็น boolean จริง ๆ ถ้าปล่อยเป็น undefined
                    // Alpine จะตั้ง attribute disabled ให้ แล้วกดวันไม่ได้ทั้งเดือน
                    isDisabled: Boolean((opts.min && key < opts.min) || (opts.max && key > opts.max)),
                });
            }

            return cells;
        },

        shiftMonth(step) {
            this.cursor = new Date(this.cursor.getFullYear(), this.cursor.getMonth() + step, 1);
        },

        pick(cell) {
            if (!cell || cell.isDisabled) return;

            this.$wire.set(model, cell.key);
            this.open = false;
        },

        goToday() {
            const key = this.toKey(new Date());
            this.cursor = this.startOfMonth(new Date());
            this.$wire.set(model, key);
            this.open = false;
        },

        toggle() {
            this.open = !this.open;
            if (this.open) {
                const d = this.toDate(this.value);
                this.cursor = this.startOfMonth(d ?? new Date());
            }
        },
    }));
});

/**
 * กล่องยืนยันกลางของแอป ใช้คู่กับ <x-app-dialog /> ใน layouts.app
 *
 * ลงทะเบียนที่นี่แทนใน Blade เพราะ alpine:init เกิดครั้งเดียวตอนโหลดหน้าแรก
 * ผู้ใช้ที่ล็อกอินแล้วถูกพาเข้าแอปด้วย wire:navigate จะไม่ได้ store ถ้าฝังไว้ในหน้า
 */
document.addEventListener('alpine:init', () => {
    Alpine.store('confirm', {
        open: false,
        title: '',
        body: '',
        notes: [],
        tone: 'info',
        confirmLabel: 'ยืนยัน',
        cancelLabel: 'ยกเลิก',
        action: null,

        ask(options = {}) {
            this.title = options.title ?? 'ยืนยันการทำรายการ';
            this.body = options.body ?? '';
            this.notes = options.notes ?? [];
            this.tone = options.tone ?? 'info';
            this.confirmLabel = options.confirmLabel ?? 'ยืนยัน';
            this.cancelLabel = options.cancelLabel ?? 'ยกเลิก';
            this.action = options.action ?? null;
            this.open = true;

            // กันหน้าเลื่อนอยู่ข้างหลังกล่อง
            document.body.style.overflow = 'hidden';
        },

        accept() {
            const run = this.action;
            this.close();
            if (typeof run === 'function') run();
        },

        dismiss() {
            this.close();
        },

        close() {
            this.open = false;
            this.action = null;
            document.body.style.overflow = '';
        },
    });
});

/**
 * แบบรับทราบความเสี่ยงและกติกา: ต้องเลื่อนอ่านจนจบก่อนจึงติ๊กยอมรับและเซ็นได้
 *
 * readGate(model) ผูกกับ property ของ Livewire ที่เก็บว่าอ่านจบแล้ว (เช่น consents.0.read)
 * ตั้งค่าแบบไม่ยิงคำขอ ($wire.set(..., false)) ค่าไปพร้อมกับคำขอถัดไป เซิร์ฟเวอร์ตรวจซ้ำตอนบันทึก
 * กล่องที่สั้นจนไม่ต้องเลื่อนถือว่าอ่านจบ
 */
document.addEventListener('alpine:init', () => {
    window.Alpine.data('readGate', (model) => ({
        done: false,
        pct: 0,

        init() {
            this.done = !! this.$wire.get(model);
            this.pct = this.done ? 100 : 0;
            this.$nextTick(() => this.check());
        },

        check() {
            const box = this.$refs.box;

            if (! box || this.done) return;

            const max = box.scrollHeight - box.clientHeight;
            this.pct = max <= 8 ? 100 : Math.min(100, Math.round((box.scrollTop / max) * 100));

            if (max - box.scrollTop <= 24) this.finish();
        },

        finish() {
            if (this.done) return;
            this.done = true;
            this.pct = 100;
            this.$wire.set(model, true, false);
        },
    }));

    /**
     * ช่องเซ็นชื่อ: วาดด้วยนิ้ว ปากกา หรือเมาส์ ส่งเป็น PNG พื้นโปร่งใส (data URL) เข้า property ของ Livewire
     * ความละเอียดภายในคงที่ 900×260 ไม่ขึ้นกับขนาดจอ ย่อขยายหน้าจอแล้วลายเซ็นไม่หาย
     * ใช้กับ wire:ignore เสมอ ไม่งั้น Livewire จะล้างผืนผ้าใบทุกครั้งที่ render
     */
    window.Alpine.data('signaturePad', (model) => ({
        // ต้องประกาศไว้ตรงนี้ ไม่งั้น Alpine เก็บค่าที่ตั้งใน init() ไว้ที่ x-data ชั้นนอก
        // (เช่น readGate) แล้วช่องเซ็นสองช่องในแบบเดียวกันจะใช้ผืนผ้าใบเดียวกัน
        canvas: null,
        ctx: null,
        empty: true,
        drawing: false,
        last: null,

        init() {
            // หาผืนผ้าใบเอง ตอน init() ของ x-data ตัว x-ref ของลูกยังไม่ถูกลงทะเบียน ($refs ยังว่าง)
            const canvas = this.canvas = this.$el.querySelector('canvas');
            this.ctx = canvas.getContext('2d');
            this.ctx.lineCap = 'round';
            this.ctx.lineJoin = 'round';
            this.ctx.strokeStyle = '#0f2a3f';

            const saved = this.$wire.get(model);

            if (saved) {
                const img = new Image();
                img.onload = () => this.ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
                img.src = saved;
                this.empty = false;
            }
        },

        point(e) {
            const r = this.canvas.getBoundingClientRect();

            return {
                x: (e.clientX - r.left) * (this.canvas.width / r.width),
                y: (e.clientY - r.top) * (this.canvas.height / r.height),
                w: e.pressure && e.pointerType === 'pen' ? 2 + e.pressure * 4 : 4.2,
            };
        },

        start(e) {
            if (e.button > 0) return;
            e.preventDefault();
            this.canvas.setPointerCapture?.(e.pointerId);
            this.drawing = true;
            this.last = this.point(e);
            // จุดเดียวก็เห็นหมึก
            this.ctx.beginPath();
            this.ctx.fillStyle = this.ctx.strokeStyle;
            this.ctx.arc(this.last.x, this.last.y, this.last.w / 2, 0, Math.PI * 2);
            this.ctx.fill();
        },

        move(e) {
            if (! this.drawing) return;
            e.preventDefault();
            const p = this.point(e);
            const mid = { x: (this.last.x + p.x) / 2, y: (this.last.y + p.y) / 2 };
            this.ctx.lineWidth = (this.last.w + p.w) / 2;
            this.ctx.beginPath();
            this.ctx.moveTo(this.last.mx ?? this.last.x, this.last.my ?? this.last.y);
            this.ctx.quadraticCurveTo(this.last.x, this.last.y, mid.x, mid.y);
            this.ctx.stroke();
            this.last = { ...p, mx: mid.x, my: mid.y };
            this.empty = false;
        },

        end() {
            if (! this.drawing) return;

            // ต่อเส้นช่วงสุดท้ายจากจุดกึ่งกลางถึงจุดที่ยกนิ้ว
            if (this.last?.mx !== undefined) {
                this.ctx.beginPath();
                this.ctx.moveTo(this.last.mx, this.last.my);
                this.ctx.lineTo(this.last.x, this.last.y);
                this.ctx.stroke();
            }

            this.drawing = false;
            this.empty = false;
            this.commit();
        },

        commit() {
            this.$wire.set(model, this.empty ? '' : this.canvas.toDataURL('image/png'), false);
        },

        clear() {
            this.ctx.clearRect(0, 0, this.canvas.width, this.canvas.height);
            this.empty = true;
            this.commit();
        },

        /** ใช้ชื่อที่พิมพ์เป็นลายเซ็น สำหรับคนที่วาดบนจอไม่สะดวก */
        typeName(name) {
            name = String(name ?? '').trim();

            if (! name) return;

            const c = this.canvas;
            this.ctx.clearRect(0, 0, c.width, c.height);
            let size = 64;
            this.ctx.fillStyle = this.ctx.strokeStyle;
            this.ctx.textAlign = 'center';
            this.ctx.textBaseline = 'middle';

            do {
                this.ctx.font = `italic 500 ${size}px "IBM Plex Sans Thai", "Sarabun", sans-serif`;
                size -= 4;
            } while (this.ctx.measureText(name).width > c.width - 80 && size > 24);

            this.ctx.fillText(name, c.width / 2, c.height / 2 + 6);
            this.empty = false;
            this.commit();
        },
    }));
});
