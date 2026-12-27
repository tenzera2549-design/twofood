/**
 * TwoFood Customer - Realtime Order Status Notification Popup
 * รองรับ Supabase Realtime + Fallback Sync เมื่อไม่ได้เชื่อมต่อ Realtime หรือกลับมาออนไลน์
 */

(function () {
    'use strict';

    let audioCtx = null;
    let audioUnlocked = false;
    let orderPollingStopped = false;
    let orderPollTimer = null;
    let isCheckingOrders = false;
    let activeFetchController = null;
    const FALLBACK_POLL_MS    = 15000;
    const NOTIFIED_STATUS_KEY = 'twofood_notified_order_statuses';
    const READ_STATUS_KEY     = 'twofood_read_order_statuses';
    const NOTIF_HISTORY_KEY   = 'twofood_notif_history';
    const NOTIF_UNREAD_KEY    = 'twofood_notif_unread';

    // =========================================================================
    // 1. Web Audio API Engine (User-gesture unlocked)
    // =========================================================================
    function getAudioContext() {
        if (!audioUnlocked) return null;
        if (!audioCtx) {
            const AudioContextClass = window.AudioContext || window.webkitAudioContext;
            if (AudioContextClass) audioCtx = new AudioContextClass();
        }
        if (audioCtx && audioCtx.state === 'suspended') {
            audioCtx.resume().catch(() => {});
        }
        return audioCtx;
    }

    function unlockAudio() {
        audioUnlocked = true;
        try { getAudioContext(); } catch (e) {}
    }

    document.addEventListener('click', unlockAudio, { once: true, passive: true });
    document.addEventListener('touchstart', unlockAudio, { once: true, passive: true });

    function playFoodReadySound(isCooking = false) {
        try {
            const ctx = getAudioContext();
            if (!ctx) return;
            const now = ctx.currentTime;
            const notes = isCooking ? [
                { freq: 440.00, start: 0.00, duration: 0.20 },
                { freq: 554.37, start: 0.18, duration: 0.35 },
            ] : [
                { freq: 523.25, start: 0.00, duration: 0.22 },
                { freq: 659.25, start: 0.18, duration: 0.22 },
                { freq: 783.99, start: 0.36, duration: 0.60 },
            ];

            notes.forEach(n => {
                const osc = ctx.createOscillator();
                const gain = ctx.createGain();
                osc.type = 'triangle';
                osc.frequency.setValueAtTime(n.freq, now + n.start);
                gain.gain.setValueAtTime(0.001, now + n.start);
                gain.gain.linearRampToValueAtTime(0.45, now + n.start + 0.03);
                gain.gain.exponentialRampToValueAtTime(0.001, now + n.start + n.duration);
                osc.connect(gain);
                gain.connect(ctx.destination);
                osc.start(now + n.start);
                osc.stop(now + n.start + n.duration + 0.05);
            });
        } catch (e) {}
    }

    window.playFoodReadySound = playFoodReadySound;

    // =========================================================================
    // 2. Helpers & Read State Tracking
    // =========================================================================
    function escapeHtml(str) {
        if (str === null || str === undefined) return '';
        const d = document.createElement('div');
        d.textContent = String(str);
        return d.innerHTML;
    }

    function normalizeStatus(rawStatus) {
        const s = String(rawStatus || 'pending').trim().toLowerCase();
        if (['cooking', 'กำลังทำ', 'กำลังปรุง'].includes(s)) return 'cooking';
        if (['completed', 'finished', 'done', 'เสร็จแล้ว', 'พร้อมรับ'].includes(s)) return 'completed';
        if (['cancelled', 'canceled', 'ยกเลิก'].includes(s)) return 'cancelled';
        return 'pending';
    }

    function formatTimeThai(ts) {
        if (!ts) return '--:-- น.';
        const str = String(ts).trim();
        const match = str.match(/(\d{2}):(\d{2})/);
        if (match) return `${match[1]}:${match[2]} น.`;
        const dt = new Date(str);
        if (!isNaN(dt.getTime())) {
            return dt.getHours().toString().padStart(2, '0') + ':' + dt.getMinutes().toString().padStart(2, '0') + ' น.';
        }
        return '--:-- น.';
    }

    function getStoredList(key) {
        try {
            const arr = JSON.parse(localStorage.getItem(key) || '[]');
            return Array.isArray(arr) ? arr : [];
        } catch (e) {
            return [];
        }
    }

    function addStoredKey(key, value) {
        try {
            const list = getStoredList(key);
            if (!list.includes(value)) {
                list.push(value);
                if (list.length > 80) list.shift();
                localStorage.setItem(key, JSON.stringify(list));
            }
        } catch (e) {}
    }

    function isStatusHandled(orderId, normStatus) {
        const statusKey = `${orderId}_${normStatus}`;
        const notified = getStoredList(NOTIFIED_STATUS_KEY);
        const readList = getStoredList(READ_STATUS_KEY);
        return notified.includes(statusKey) || readList.includes(statusKey);
    }

    function markStatusRead(orderId, normStatus) {
        const statusKey = `${orderId}_${normStatus}`;
        addStoredKey(NOTIFIED_STATUS_KEY, statusKey);
        addStoredKey(READ_STATUS_KEY, statusKey);
    }

    // =========================================================================
    // 3. Notification History (Bell Center)
    // =========================================================================
    function saveNotifHistory(order) {
        try {
            const history = getStoredList(NOTIF_HISTORY_KEY);
            const normStatus = normalizeStatus(order.status);
            const timeStr = formatTimeThai(order.updated_at || new Date().toISOString());

            const existing = history.findIndex(h => Number(h.order_id) === Number(order.order_id));
            const entry = {
                order_id: order.order_id,
                status:   normStatus,
                items:    order.item_summary || '',
                pickup:   order.pickup_time ? String(order.pickup_time).substring(0, 5) + ' น.' : '',
                time:     timeStr,
            };

            if (existing >= 0) {
                history[existing] = entry;
            } else {
                history.push(entry);
                const unread = (parseInt(localStorage.getItem(NOTIF_UNREAD_KEY) || '0', 10) || 0) + 1;
                localStorage.setItem(NOTIF_UNREAD_KEY, String(unread));
            }

            if (history.length > 30) history.shift();
            localStorage.setItem(NOTIF_HISTORY_KEY, JSON.stringify(history));
            if (typeof window.updateNotifDot === 'function') window.updateNotifDot();
        } catch (e) {}
    }

    // =========================================================================
    // 4. TwoFood Mascot + 3-Step Order Status Popup UI
    // =========================================================================
    function injectPopupStyles() {
        if (document.getElementById('tf-order-popup-styles')) return;
        const style = document.createElement('style');
        style.id = 'tf-order-popup-styles';
        style.textContent = `
            @keyframes tfPopIn {
                from { opacity: 0; transform: scale(0.92) translateY(14px); }
                to   { opacity: 1; transform: scale(1) translateY(0); }
            }
            @keyframes tfBellSwing {
                0%, 100% { transform: rotate(0deg); }
                20% { transform: rotate(12deg); }
                40% { transform: rotate(-10deg); }
                60% { transform: rotate(6deg); }
                80% { transform: rotate(-4deg); }
            }
            .tf-status-overlay {
                position: fixed; inset: 0; z-index: 99999;
                background: rgba(15, 23, 42, 0.58);
                backdrop-filter: blur(7px);
                -webkit-backdrop-filter: blur(7px);
                display: flex; align-items: center; justify-content: center;
                padding: 16px; font-family: 'Prompt', sans-serif;
            }
            .tf-status-card {
                width: 100%; max-width: 470px;
                background: #ffffff;
                border-radius: 28px;
                box-shadow: 0 24px 60px rgba(76, 29, 149, 0.35);
                overflow: visible;
                position: relative;
                animation: tfPopIn 0.28s cubic-bezier(0.16, 1, 0.3, 1);
                border: 2px solid #ede9fe;
            }
            .tf-status-header {
                background: linear-gradient(135deg, #6d28d9 0%, #7c3aed 65%, #9333ea 100%);
                border-radius: 26px 26px 0 0;
                padding: 18px 20px 26px;
                color: #ffffff;
                position: relative;
                display: flex; align-items: center; gap: 12px;
            }
            .tf-mascot-wrap {
                width: 74px; height: 74px; flex-shrink: 0;
                margin-top: -28px;
                filter: drop-shadow(0 6px 12px rgba(30, 27, 75, 0.3));
            }
            .tf-bell-badge {
                width: 42px; height: 42px; border-radius: 14px;
                background: rgba(255, 255, 255, 0.18);
                display: flex; align-items: center; justify-content: center;
                font-size: 1.35rem; color: #fde047; flex-shrink: 0;
                animation: tfBellSwing 1.8s ease-in-out infinite;
            }
            .tf-close-x {
                position: absolute; top: 12px; right: 12px;
                width: 32px; height: 32px; border-radius: 50%;
                background: rgba(255,255,255,0.2); border: none;
                color: #ffffff; font-size: 1.15rem; font-weight: 700;
                display: flex; align-items: center; justify-content: center;
                cursor: pointer; transition: background 0.18s;
            }
            .tf-close-x:hover { background: rgba(255,255,255,0.34); }
            .tf-status-body {
                padding: 0 20px 22px;
                margin-top: -14px;
                position: relative;
            }
            .tf-order-pill {
                display: inline-flex; align-items: center; gap: 6px;
                background: linear-gradient(135deg, #7c3aed, #6d28d9);
                color: #ffffff; font-weight: 800; font-size: 0.92rem;
                padding: 6px 18px; border-radius: 999px;
                box-shadow: 0 6px 16px rgba(109, 40, 217, 0.28);
                margin-bottom: 14px;
            }
            .tf-timeline-box {
                background: #f8f7ff;
                border: 1.5px solid #ede9fe;
                border-radius: 20px;
                padding: 16px 10px 14px;
                margin-bottom: 14px;
            }
            .tf-timeline-grid {
                display: grid; grid-template-columns: repeat(3, 1fr);
                position: relative; align-items: start;
            }
            .tf-step { text-align: center; position: relative; z-index: 2; padding: 0 4px; }
            .tf-step-circle {
                width: 46px; height: 46px; border-radius: 50%;
                margin: 0 auto 8px;
                display: flex; align-items: center; justify-content: center;
                font-size: 1.25rem; font-weight: 700;
                background: #e2e8f0; color: #94a3b8;
                border: 3px solid #ffffff;
                box-shadow: 0 4px 10px rgba(15, 23, 42, 0.08);
            }
            .tf-step.is-purple .tf-step-circle {
                background: linear-gradient(135deg, #7c3aed, #6d28d9);
                color: #ffffff;
                box-shadow: 0 6px 16px rgba(124, 58, 237, 0.35);
            }
            .tf-step.is-green .tf-step-circle {
                background: linear-gradient(135deg, #10b981, #059669);
                color: #ffffff;
                box-shadow: 0 6px 18px rgba(16, 185, 129, 0.4);
            }
            .tf-step-label {
                font-size: 0.78rem; font-weight: 700; color: #94a3b8; line-height: 1.25;
            }
            .tf-step.is-purple .tf-step-label { color: #5b21b6; }
            .tf-step.is-green .tf-step-label {
                background: #10b981; color: #ffffff;
                display: inline-block; padding: 2px 10px; border-radius: 999px;
            }
            .tf-step-time {
                font-size: 0.72rem; color: #64748b; font-weight: 600; margin-top: 3px;
            }
            .tf-line-bg {
                position: absolute; top: 22px; left: 16%; right: 16%; height: 4px;
                background: #e2e8f0; border-radius: 999px; z-index: 1;
            }
            .tf-line-fill {
                height: 100%; border-radius: 999px;
                background: linear-gradient(90deg, #7c3aed, #10b981);
                transition: width 0.35s ease;
            }
            .tf-msg-box {
                background: #f5f3ff;
                border: 1.5px solid #ddd6fe;
                border-radius: 18px;
                padding: 13px 16px;
                display: flex; align-items: center; gap: 12px;
                text-align: left;
                margin-bottom: 16px;
            }
            .tf-msg-icon {
                width: 44px; height: 44px; border-radius: 14px;
                background: #ffffff; border: 1.5px solid #ddd6fe;
                display: flex; align-items: center; justify-content: center;
                font-size: 1.4rem; color: #7c3aed; flex-shrink: 0;
            }
            .tf-ack-btn {
                width: 100%; min-height: 48px; border: none; border-radius: 999px;
                background: linear-gradient(135deg, #7c3aed, #6d28d9);
                color: #ffffff; font-weight: 800; font-size: 0.98rem;
                box-shadow: 0 8px 20px rgba(109, 40, 217, 0.32);
                cursor: pointer; transition: transform 0.15s, opacity 0.15s;
            }
            .tf-ack-btn:hover { opacity: 0.95; transform: translateY(-1px); }
        `;
        document.head.appendChild(style);
    }

    function getMascotSvg() {
        return `
        <svg viewBox="0 0 120 120" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
            <circle cx="60" cy="60" r="54" fill="#ede9fe" stroke="#ffffff" stroke-width="4"/>
            <!-- Hair back -->
            <circle cx="60" cy="52" r="32" fill="#3b264d"/>
            <circle cx="32" cy="36" r="10" fill="#3b264d"/>
            <!-- Face -->
            <circle cx="60" cy="56" r="24" fill="#ffe0bd"/>
            <!-- Hair bangs -->
            <path d="M36 52 Q48 34 60 44 Q72 34 84 52 Q76 30 60 30 Q44 30 36 52Z" fill="#3b264d"/>
            <!-- Happy eyes -->
            <path d="M46 55 Q50 50 54 55" stroke="#2d1a3d" stroke-width="3" fill="none" stroke-linecap="round"/>
            <path d="M66 55 Q70 50 74 55" stroke="#2d1a3d" stroke-width="3" fill="none" stroke-linecap="round"/>
            <!-- Blush & Smile -->
            <circle cx="44" cy="62" r="4" fill="#fda4af" opacity="0.7"/>
            <circle cx="76" cy="62" r="4" fill="#fda4af" opacity="0.7"/>
            <path d="M54 64 Q60 72 66 64 Z" fill="#e11d48"/>
            <!-- Apron -->
            <path d="M38 82 Q60 76 82 82 L86 106 Q60 112 34 106 Z" fill="#6d28d9"/>
            <rect x="46" y="88" width="28" height="12" rx="4" fill="#ffffff" opacity="0.92"/>
            <text x="60" y="97" text-anchor="middle" font-size="8" font-weight="800" fill="#6d28d9">Twofood</text>
            <!-- Megaphone -->
            <polygon points="82,66 106,54 106,80 82,70" fill="#facc15" stroke="#ffffff" stroke-width="2"/>
            <rect x="76" y="65" width="8" height="7" rx="2" fill="#7c3aed"/>
        </svg>`;
    }

    function showOrderStatusModal(order) {
        injectPopupStyles();

        const existingModal = document.getElementById('foodReadyModal');
        if (existingModal) existingModal.remove();

        const orderId    = order.order_id;
        const normStatus = normalizeStatus(order.status);
        const orderedAt  = formatTimeThai(order.ordered_at || order.created_at);
        const cookingAt  = (normStatus === 'cooking' || normStatus === 'completed')
            ? formatTimeThai(order.cooking_at || order.updated_at)
            : '--:-- น.';
        const completedAt = (normStatus === 'completed')
            ? formatTimeThai(order.completed_at || order.updated_at)
            : '--:-- น.';

        const step1Class = 'is-purple';
        const step2Class = (normStatus === 'cooking' || normStatus === 'completed') ? 'is-purple' : '';
        const step3Class = (normStatus === 'completed') ? 'is-green' : '';
        const lineWidth  = normStatus === 'completed' ? '100%' : (normStatus === 'cooking' ? '50%' : '0%');

        let statusHeadline = 'ร้านได้รับออเดอร์ของคุณแล้ว';
        let statusSubtext  = 'กำลังเตรียมคิวทำอาหารให้คุณอยู่ครับ 💜';
        if (normStatus === 'cooking') {
            statusHeadline = 'ตอนนี้แม่ค้ากำลังทำอาหารให้คุณอยู่ครับ';
            statusSubtext  = 'โปรดรอสักครู่ เมื่อทำเสร็จแล้วจะแจ้งเตือนทันที 💜';
        } else if (normStatus === 'completed') {
            statusHeadline = 'อาหารของคุณทำเสร็จแล้ว';
            statusSubtext  = 'สามารถมารับอาหารได้เลยครับ 💜';
        } else if (normStatus === 'cancelled') {
            statusHeadline = 'ออเดอร์นี้ถูกยกเลิกแล้ว';
            statusSubtext  = 'หากมีข้อสงสัยสามารถทักแชทสอบถามร้านได้เลยครับ';
        }

        const overlay = document.createElement('div');
        overlay.id = 'foodReadyModal';
        overlay.className = 'tf-status-overlay';
        overlay.setAttribute('role', 'dialog');
        overlay.setAttribute('aria-modal', 'true');

        overlay.innerHTML = `
            <div class="tf-status-card">
                <div class="tf-status-header">
                    <div class="tf-mascot-wrap">${getMascotSvg()}</div>
                    <div style="min-width:0; flex:1; padding-right:26px;">
                        <div style="font-size:1.12rem; font-weight:800; line-height:1.2;">อัปเดตสถานะ<span style="color:#fde047;">ล่าสุด!</span></div>
                        <div style="font-size:0.8rem; opacity:0.9;">จากร้าน Twofood</div>
                    </div>
                    <div class="tf-bell-badge" title="แจ้งเตือน"><i class="bi bi-bell-fill"></i></div>
                    <button type="button" class="tf-close-x" id="btn-x-food-ready" aria-label="ปิดหน้าต่าง">&times;</button>
                </div>

                <div class="tf-status-body text-center">
                    <div class="tf-order-pill">
                        <i class="bi bi-receipt"></i> ออเดอร์ #${escapeHtml(orderId)}
                    </div>

                    <div class="tf-timeline-box">
                        <div class="tf-timeline-grid">
                            <div class="tf-line-bg"><div class="tf-line-fill" style="width:${lineWidth};"></div></div>

                            <div class="tf-step ${step1Class}">
                                <div class="tf-step-circle"><i class="bi bi-cart-fill"></i></div>
                                <div class="tf-step-label">สั่งอาหารแล้ว</div>
                                <div class="tf-step-time">${escapeHtml(orderedAt)}</div>
                            </div>

                            <div class="tf-step ${step2Class}">
                                <div class="tf-step-circle"><i class="bi bi-fire"></i></div>
                                <div class="tf-step-label">กำลังทำอาหาร</div>
                                <div class="tf-step-time">${escapeHtml(cookingAt)}</div>
                            </div>

                            <div class="tf-step ${step3Class}">
                                <div class="tf-step-circle"><i class="bi bi-check-lg"></i></div>
                                <div class="tf-step-label">เสร็จแล้ว</div>
                                <div class="tf-step-time">${escapeHtml(completedAt)}</div>
                            </div>
                        </div>
                    </div>

                    <div class="tf-msg-box">
                        <div class="tf-msg-icon">👨‍🍳</div>
                        <div style="min-width:0;">
                            <div style="font-weight:800; font-size:0.96rem; color:#4c1d95; line-height:1.3;">${escapeHtml(statusHeadline)}</div>
                            <div style="font-size:0.82rem; color:#475569; margin-top:2px;">${escapeHtml(statusSubtext)}</div>
                        </div>
                    </div>

                    <button type="button" class="tf-ack-btn" id="btn-close-food-ready">
                        <i class="bi bi-check-circle-fill me-1"></i> รับทราบแล้ว
                    </button>
                </div>
            </div>
        `;

        document.body.appendChild(overlay);

        function closePopup() {
            markStatusRead(orderId, normStatus);
            if (document.activeElement && overlay.contains(document.activeElement)) {
                document.activeElement.blur();
            }
            overlay.style.opacity = '0';
            overlay.style.transition = 'opacity 0.22s ease';
            setTimeout(() => overlay.remove(), 220);
        }

        document.getElementById('btn-close-food-ready').addEventListener('click', closePopup);
        document.getElementById('btn-x-food-ready').addEventListener('click', closePopup);

        if ("Notification" in window && Notification.permission === "granted") {
            try {
                new Notification(`อัปเดตสถานะออเดอร์ #${orderId} - TwoFood`, {
                    body: statusHeadline
                });
            } catch (e) {}
        }
    }

    // =========================================================================
    // 5. Realtime + Initial/Reconnect Sync Engine
    // =========================================================================
    function isUserLoggedIn() {
        const meta = document.querySelector('meta[name="tf-logged-in"]');
        if (meta && meta.getAttribute('content') === '0') return false;
        if (window.TF_LOGGED_IN === false) return false;
        return true;
    }

    function processIncomingOrder(order) {
        if (!order || !order.order_id) return;
        const orderId    = Number(order.order_id);
        const normStatus = normalizeStatus(order.status);
        const normalizedOrder = Object.assign({}, order, { status: normStatus });

        window.dispatchEvent(new CustomEvent('tf:orderStatusUpdated', { detail: normalizedOrder }));

        if (isStatusHandled(orderId, normStatus)) {
            return;
        }

        saveNotifHistory(normalizedOrder);

        if (normStatus === 'cooking' || normStatus === 'completed') {
            addStoredKey(NOTIFIED_STATUS_KEY, `${orderId}_${normStatus}`);
            playFoodReadySound(normStatus === 'cooking');
            showOrderStatusModal(normalizedOrder);
        } else {
            // บันทึกสถานะเริ่มต้น (เช่น pending) เพื่อไม่ให้เด้งย้อนหลัง
            addStoredKey(NOTIFIED_STATUS_KEY, `${orderId}_${normStatus}`);
        }
    }

    function checkCustomerOrders() {
        if (orderPollingStopped || !isUserLoggedIn() || document.hidden || isCheckingOrders) return;
        isCheckingOrders = true;
        if (activeFetchController) {
            try { activeFetchController.abort(); } catch (e) {}
        }
        activeFetchController = (typeof AbortController !== 'undefined') ? new AbortController() : null;
        const timeoutId = activeFetchController ? setTimeout(() => activeFetchController.abort(), 10000) : null;

        fetch('api_check_customer_orders.php', {
            cache: 'no-store',
            signal: activeFetchController ? activeFetchController.signal : undefined
        })
            .then(res => {
                if (res.status === 401 || res.status === 403) {
                    orderPollingStopped = true;
                    if (orderPollTimer) clearInterval(orderPollTimer);
                    return null;
                }
                if (!res.ok) return null;
                return res.json();
            })
            .then(data => {
                if (!data || !data.success) return;
                const targetList = data.active_orders || data.orders || [];
                targetList.forEach(processIncomingOrder);
            })
            .catch(() => {})
            .finally(() => {
                if (timeoutId) clearTimeout(timeoutId);
                isCheckingOrders = false;
            });
    }

    // รับ Event จาก Supabase Realtime (ตาราง order_status_events ของ user_id นี้โดยตรง)
    window.addEventListener('tf:realtimeOrderStatusChanged', (e) => {
        const row = e && e.detail ? e.detail : null;
        if (!row || !row.order_id) return;
        processIncomingOrder(row);
    });

    // เมื่อ Reconnect กลับมาออนไลน์ ให้ดึงสถานะล่าสุดเพื่อป้องกันตกหล่น
    window.addEventListener('tf:realtimeReconnected', () => {
        checkCustomerOrders();
    });

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && !orderPollingStopped && isUserLoggedIn()) {
            checkCustomerOrders();
        }
    });

    document.addEventListener('DOMContentLoaded', () => {
        if (!isUserLoggedIn()) return;
        checkCustomerOrders();

        // ใช้ Supabase Realtime เป็นหลัก; เปิด fallback polling เฉพาะกรณีไม่ได้ตั้งค่า Realtime
        const rtCfg = window.TWOFOOD_REALTIME_CONFIG || {};
        if (!rtCfg.enabled) {
            orderPollTimer = setInterval(checkCustomerOrders, FALLBACK_POLL_MS);
        }
    });

    window.showOrderStatusModal = showOrderStatusModal;

})();
