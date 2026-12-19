/**
 * TwoFood Admin - Sound Notification & Real-time Order Monitoring Engine
 * เล่นเสียง "ปิ้งป่อง!" แจ้งเตือนเมื่อมีออเดอร์ใหม่เข้ามา + รวมระบบ Notification Center สำหรับแอดมิน/ห้องครัว
 */

(function () {
    'use strict';

    let audioCtx = null;
    let lastMaxOrderId = null;
    let isAudioUnlocked = false;

    const ADMIN_NOTIF_HISTORY_KEY = 'twofood_admin_notif_history';
    const ADMIN_NOTIF_UNREAD_KEY  = 'twofood_admin_notif_unread';

    // =========================================================================
    // 1. Web Audio API Engine: เสียงกระดิ่ง "ปิ้งป่อง!" (Ding-Dong)
    // =========================================================================
    function getAudioContext() {
        if (!audioCtx) {
            const AudioContextClass = window.AudioContext || window.webkitAudioContext;
            if (AudioContextClass) audioCtx = new AudioContextClass();
        }
        if (audioCtx && audioCtx.state === 'suspended') audioCtx.resume();
        return audioCtx;
    }

    function unlockAudio() {
        try {
            const ctx = getAudioContext();
            if (ctx && ctx.state === 'running') isAudioUnlocked = true;
        } catch (e) {}
    }

    document.addEventListener('click', unlockAudio, { once: false });
    document.addEventListener('touchstart', unlockAudio, { once: false });

    function playDingDongSound() {
        try {
            const ctx = getAudioContext();
            if (!ctx) return;
            const now = ctx.currentTime;

            // โน้ต 1: "ปิ้ง!"
            const osc1 = ctx.createOscillator();
            const gain1 = ctx.createGain();
            osc1.type = 'sine';
            osc1.frequency.setValueAtTime(659.25, now);
            gain1.gain.setValueAtTime(0.001, now);
            gain1.gain.linearRampToValueAtTime(0.4, now + 0.02);
            gain1.gain.exponentialRampToValueAtTime(0.001, now + 0.45);
            osc1.connect(gain1);
            gain1.connect(ctx.destination);
            osc1.start(now);
            osc1.stop(now + 0.5);

            // โน้ต 2: "ป่อง!"
            const osc2 = ctx.createOscillator();
            const gain2 = ctx.createGain();
            osc2.type = 'sine';
            osc2.frequency.setValueAtTime(523.25, now + 0.22);
            gain2.gain.setValueAtTime(0.001, now + 0.22);
            gain2.gain.linearRampToValueAtTime(0.5, now + 0.24);
            gain2.gain.exponentialRampToValueAtTime(0.001, now + 0.9);
            osc2.connect(gain2);
            gain2.connect(ctx.destination);
            osc2.start(now + 0.22);
            osc2.stop(now + 0.95);
        } catch (e) {
            console.error("Error playing sound:", e);
        }
    }

    window.playDingDongSound = playDingDongSound;

    // =========================================================================
    // 2. Storage Helpers & Notification Center
    // =========================================================================
    function getAdminNotifHistory() {
        try { return JSON.parse(localStorage.getItem(ADMIN_NOTIF_HISTORY_KEY) || '[]'); }
        catch (e) { return []; }
    }

    function saveAdminNotif(order) {
        try {
            const history = getAdminNotifHistory();
            const now = new Date();
            const timeStr = now.getHours().toString().padStart(2,'0') + ':' + now.getMinutes().toString().padStart(2,'0') + ' น.';

            const entry = {
                order_id: order.order_id,
                name:     order.display_name || 'ลูกค้า',
                amount:   order.total_amount ? parseFloat(order.total_amount).toFixed(2) : '0.00',
                time:     timeStr
            };

            // ป้องกันรายการซ้ำ
            if (!history.some(h => h.order_id === entry.order_id)) {
                history.push(entry);
                if (history.length > 30) history.shift();
                localStorage.setItem(ADMIN_NOTIF_HISTORY_KEY, JSON.stringify(history));

                const unread = parseInt(localStorage.getItem(ADMIN_NOTIF_UNREAD_KEY) || '0') + 1;
                localStorage.setItem(ADMIN_NOTIF_UNREAD_KEY, String(unread));
            }

            updateAdminNotifUI();
        } catch (e) {}
    }

    function updateAdminNotifUI() {
        const badge = document.getElementById('admin-notif-count-badge');
        const sidebarBadges = document.querySelectorAll('.adm-d-menu-badge');
        const unread = parseInt(localStorage.getItem(ADMIN_NOTIF_UNREAD_KEY) || '0');
        
        if (badge) {
            if (unread > 0) {
                badge.textContent = unread;
                badge.style.display = 'flex';
            } else {
                badge.textContent = '';
                badge.style.display = 'none';
            }
        }

        sidebarBadges.forEach(el => {
            if (unread > 0) {
                el.textContent = unread;
                el.style.display = 'inline-block';
            } else {
                el.textContent = '';
                el.style.display = 'none';
            }
        });
    }

    window.toggleAdminNotifCenter = function(evt) {
        if (evt && typeof evt.stopPropagation === 'function') {
            evt.stopPropagation();
        }
        const dropdown = document.getElementById('admin-notif-dropdown');
        if (!dropdown) return;

        // บนมือถือย้าย dropdown ออกมาไว้ใต้ body ชั่วคราวเพื่อให้ position: fixed อ้างอิงขอบจอ 100%
        if (window.innerWidth <= 767 && dropdown.parentElement !== document.body) {
            document.body.appendChild(dropdown);
        }

        const isVisible = dropdown.style.display === 'block';

        if (!isVisible) {
            window.scrollTo({ top: 0, behavior: 'smooth' });
            dropdown.style.display = 'block';
            renderAdminNotifList();
            localStorage.setItem(ADMIN_NOTIF_UNREAD_KEY, '0');
            updateAdminNotifUI();

            const notifBtn = document.getElementById('admin-notif-btn');
            if (notifBtn) {
                notifBtn.style.transition = 'transform 0.25s cubic-bezier(0.175, 0.885, 0.32, 1.275)';
                notifBtn.style.transform = 'scale(1.15)';
                setTimeout(() => { notifBtn.style.transform = 'none'; }, 300);
            }
        } else {
            dropdown.style.display = 'none';
        }
    };

    window.clearAdminNotifHistory = function() {
        localStorage.removeItem(ADMIN_NOTIF_HISTORY_KEY);
        localStorage.setItem(ADMIN_NOTIF_UNREAD_KEY, '0');
        renderAdminNotifList();
        updateAdminNotifUI();
    };

    function renderAdminNotifList() {
        const list = document.getElementById('admin-notif-list');
        const empty = document.getElementById('admin-notif-empty');
        if (!list) return;

        const history = getAdminNotifHistory();
        list.querySelectorAll('.admin-notif-item').forEach(el => el.remove());

        if (history.length === 0) {
            if (empty) empty.style.display = 'block';
            return;
        }
        if (empty) empty.style.display = 'none';

        [...history].reverse().forEach(n => {
            const item = document.createElement('div');
            item.className = 'admin-notif-item';
            item.style.cssText = 'padding:10px 16px; border-bottom:1px solid #f1f5f9; display:flex; align-items:flex-start; gap:10px; text-align:left;';
            item.innerHTML = `
                <div style="width:8px; height:8px; border-radius:50%; background:#ef4444; margin-top:6px; flex-shrink:0;"></div>
                <div style="flex:1; min-width:0;">
                    <div style="font-weight:700; font-size:.88rem; color:#0f172a;">ออเดอร์ #${n.order_id} — คุณ ${n.name}</div>
                    <div style="font-size:.8rem; color:#64748b;">ยอดชำระ: <strong style="color:#d97706;">${n.amount} ฿</strong></div>
                    <div style="font-size:.72rem; color:#94a3b8; margin-top:2px;">${n.time}</div>
                </div>
            `;
            list.appendChild(item);
        });
    }

    // ปิด dropdown เมื่อคลิกข้างนอก (ยกเว้นเมื่อคลิกที่ปุ่มเปิดแจ้งเตือนใน Sidebar)
    document.addEventListener('click', function(e) {
        const wrap = document.getElementById('admin-notif-wrap');
        const dropdown = document.getElementById('admin-notif-dropdown');
        const isSidebarTrigger = e.target.closest && (e.target.closest('.adm-sidebar-notif-btn') || e.target.closest('[onclick*="toggleAdminNotifCenter"]'));
        
        if (wrap && dropdown && !wrap.contains(e.target) && !dropdown.contains(e.target) && !isSidebarTrigger && dropdown.style.display === 'block') {
            dropdown.style.display = 'none';
        }
    });

    // =========================================================================
    // 3. UI Toast Notification System
    // =========================================================================
    function showNewOrderToast(order) {
        let container = document.getElementById('admin-toast-container');
        if (!container) {
            container = document.createElement('div');
            container.id = 'admin-toast-container';
            container.style.cssText = 'position:fixed; top:20px; right:20px; z-index:99999; display:flex; flex-direction:column; gap:10px; max-width:380px; width:90%; pointer-events:none;';
            document.body.appendChild(container);
        }

        const toast = document.createElement('div');
        toast.style.cssText = `
            pointer-events: auto;
            background: linear-gradient(135deg, #1e293b, #0f172a);
            color: #ffffff;
            border-left: 5px solid #22c55e;
            padding: 16px 20px;
            border-radius: 14px;
            box-shadow: 0 20px 25px -5px rgba(0,0,0,0.3);
            animation: slideInRight 0.4s cubic-bezier(0.16, 1, 0.3, 1);
            font-family: 'Prompt', sans-serif;
        `;

        const name = order ? (order.display_name || 'ลูกค้า') : 'ลูกค้า';
        const orderId = order ? order.order_id : '';
        const amount = order ? parseFloat(order.total_amount).toLocaleString('th-TH', {minimumFractionDigits:2}) : '0.00';

        toast.innerHTML = `
            <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:6px;">
                <span style="font-weight:700; color:#22c55e; font-size:1.05rem; display:flex; align-items:center; gap:6px;">
                    <span style="font-size:1.2rem;">🔔</span> ออเดอร์ใหม่เข้ามา!
                </span>
                <span style="font-size:0.8rem; background:rgba(34,197,94,0.2); color:#4ade80; padding:2px 8px; border-radius:12px; font-weight:600;">NEW</span>
            </div>
            <div style="font-size:0.95rem; font-weight:600; color:#f8fafc; margin-bottom:4px;">
                ออเดอร์ #${orderId} — คุณ ${name}
            </div>
            <div style="font-size:0.85rem; color:#94a3b8; display:flex; justify-content:space-between; align-items:center;">
                <span>ยอดชำระ: <strong style="color:#fbbf24; font-size:0.95rem;">${amount} ฿</strong></span>
                <a href="admin_orders.php" style="color:#38bdf8; text-decoration:none; font-weight:600; font-size:0.8rem;">ดูออเดอร์ &rarr;</a>
            </div>
        `;

        container.appendChild(toast);

        setTimeout(() => {
            toast.style.transition = 'opacity 0.4s ease, transform 0.4s ease';
            toast.style.opacity = '0';
            toast.style.transform = 'translateX(100%)';
            setTimeout(() => toast.remove(), 400);
        }, 8000);

        if ("Notification" in window && Notification.permission === "granted") {
            try {
                new Notification("🍔 มีออเดอร์ใหม่เข้ามา! TwoFood", {
                    body: `ออเดอร์ #${orderId} จากคุณ ${name} (${amount} ฿)`
                });
            } catch (e) {}
        }
    }

    // =========================================================================
    // 4. Real-time Polling Engine
    // =========================================================================
    function checkOrders() {
        fetch('api_check_new_orders.php', { cache: 'no-store' })
            .then(res => res.json())
            .then(data => {
                if (!data || !data.success) return;

                const currentMaxId = data.max_order_id;

                if (lastMaxOrderId === null) {
                    lastMaxOrderId = currentMaxId;
                } else if (currentMaxId > lastMaxOrderId) {
                    console.log("New order detected! Order ID:", currentMaxId);
                    lastMaxOrderId = currentMaxId;

                    playDingDongSound();
                    if (data.latest_order) saveAdminNotif(data.latest_order);
                    showNewOrderToast(data.latest_order);

                    const pendingBadge = document.getElementById('pending-orders-badge');
                    if (pendingBadge) pendingBadge.innerText = data.pending_count;

                    if (window.location.pathname.includes('admin_orders.php') || window.location.pathname.includes('admin_dashboard.php')) {
                        setTimeout(() => { window.location.reload(); }, 2000);
                    }
                }
            })
            .catch(err => console.warn("Error polling new orders:", err));
    }

    // Initialize
    document.addEventListener('DOMContentLoaded', () => {
        if ("Notification" in window && Notification.permission === "default") {
            Notification.requestPermission();
        }

        updateAdminNotifUI();

        const testBtn = document.getElementById('btn-admin-sound-test');
        if (testBtn) {
            testBtn.addEventListener('click', (e) => {
                e.preventDefault();
                unlockAudio();
                playDingDongSound();
                
                const origText = testBtn.innerHTML;
                testBtn.innerHTML = '<i class="bi bi-volume-up-fill me-1"></i> เสียงปิ้งป่อง! 🔔';
                testBtn.classList.remove('btn-outline-warning');
                testBtn.classList.add('btn-warning');

                setTimeout(() => {
                    testBtn.innerHTML = origText;
                    testBtn.classList.remove('btn-warning');
                    testBtn.classList.add('btn-outline-warning');
                }, 1500);
            });
        }

        checkOrders();
        setInterval(checkOrders, 4000);
    });

})();
