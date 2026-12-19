/**
 * TwoFood Customer - Realtime Status & Notification Engine
 * แจ้งเตือนลูกค้าเมื่อสถานะออเดอร์เปลี่ยน: "⏳ รอดำเนินการ", "🍳 กำลังทำ", "✅ เสร็จแล้ว", "❌ ยกเลิก"
 */

(function () {
    'use strict';

    let audioCtx = null;
    let audioUnlocked = false;
    let orderPollingStopped = false;
    let orderPollTimer = null;
    let isCheckingOrders = false;
    let activeFetchController = null;
    const POLL_INTERVAL_MS    = 12000;
    const NOTIFIED_STATUS_KEY = 'twofood_notified_order_statuses';
    const NOTIF_HISTORY_KEY   = 'twofood_notif_history';
    const NOTIF_UNREAD_KEY    = 'twofood_notif_unread';

    // =========================================================================
    // 1. Web Audio API Engine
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
                gain.gain.linearRampToValueAtTime(0.5, now + n.start + 0.03);
                gain.gain.exponentialRampToValueAtTime(0.001, now + n.start + n.duration);
                osc.connect(gain);
                gain.connect(ctx.destination);
                osc.start(now + n.start);
                osc.stop(now + n.start + n.duration + 0.05);
            });
        } catch (e) {
            console.error("Error playing sound:", e);
        }
    }

    window.playFoodReadySound = playFoodReadySound;

    // =========================================================================
    // 2. Storage Helpers
    // =========================================================================
    function getNotifiedStatuses() {
        try { return JSON.parse(localStorage.getItem(NOTIFIED_STATUS_KEY) || '[]'); }
        catch (e) { return []; }
    }

    function addNotifiedStatus(statusKey) {
        try {
            const list = getNotifiedStatuses();
            if (!list.includes(statusKey)) {
                list.push(statusKey);
                localStorage.setItem(NOTIFIED_STATUS_KEY, JSON.stringify(list));
            }
        } catch (e) {}
    }

    // =========================================================================
    // 3. Notification History
    // =========================================================================
    function saveNotifHistory(order) {
        try {
            const history = JSON.parse(localStorage.getItem(NOTIF_HISTORY_KEY) || '[]');
            const now = new Date();
            const timeStr = now.getHours().toString().padStart(2,'0') + ':' + now.getMinutes().toString().padStart(2,'0') + ' น.';

            const existing = history.findIndex(h => h.order_id === order.order_id);
            const entry = {
                order_id:  order.order_id,
                status:    order.status || 'pending',
                items:     order.item_summary || '',
                pickup:    order.pickup_time ? order.pickup_time.substring(0,5) + ' น.' : '',
                time:      timeStr,
            };

            if (existing >= 0) {
                history[existing] = entry;
            } else {
                history.push(entry);
                const unread = parseInt(localStorage.getItem(NOTIF_UNREAD_KEY) || '0') + 1;
                localStorage.setItem(NOTIF_UNREAD_KEY, String(unread));
            }

            if (history.length > 30) history.shift();
            localStorage.setItem(NOTIF_HISTORY_KEY, JSON.stringify(history));

            if (typeof updateNotifDot === 'function') updateNotifDot();
        } catch (e) {}
    }

    // =========================================================================
    // 4. Modal Notification Popup UI (รองรับสถานะ: pending, cooking, completed, cancelled)
    // =========================================================================
    function showOrderStatusModal(order) {
        const existingModal = document.getElementById('foodReadyModal');
        if (existingModal) existingModal.remove();

        const modalDiv = document.createElement('div');
        modalDiv.id = 'foodReadyModal';
        modalDiv.className = 'modal fade show';
        modalDiv.style.cssText = 'display:block; background:rgba(0,0,0,0.65); z-index:99999; backdrop-filter:blur(4px); font-family:"Prompt",sans-serif;';
        modalDiv.setAttribute('tabindex', '-1');

        const items   = order.item_summary || 'รายการอาหารของคุณ';
        const orderId = order.order_id;
        const pickup  = order.pickup_time ? ` (รับเวลา ${order.pickup_time.substring(0,5)} น.)` : '';
        const status  = order.status;

        let bgGradient = 'linear-gradient(135deg, #16a34a, #15803d)';
        let emoji = '✅';
        let title = 'ออเดอร์เสร็จแล้ว!';
        let subtitle = 'ร้าน TwoFood ทำอาหารเสร็จเรียบร้อยแล้ว พร้อมให้คุณมารับ';
        let badgeColor = 'bg-success-subtle text-success border-success';
        let alertMsg = `กรุณาแสดงหน้านี้หรือแจ้ง <strong>ออเดอร์ #${orderId}</strong> ที่เคาน์เตอร์เพื่อรับอาหารครับ`;

        if (status === 'cooking') {
            bgGradient = 'linear-gradient(135deg, #2563eb, #1d4ed8)';
            emoji = '🍳';
            title = 'ร้านกำลังทำอาหารของคุณ!';
            subtitle = 'ห้องครัวกำลังประกอบอาหารสดใหม่ให้คุณ';
            badgeColor = 'bg-primary-subtle text-primary border-primary';
            alertMsg = `ออเดอร์ #${orderId} อยู่ในขั้นตอนกำลังทำอาหาร กรุณารอสักครู่นะครับ`;
        } else if (status === 'pending') {
            bgGradient = 'linear-gradient(135deg, #d97706, #b45309)';
            emoji = '⏳';
            title = 'ออเดอร์รอดำเนินการ';
            subtitle = 'ร้านได้รับคำสั่งซื้อแล้ว กำลังเตรียมคิวทำอาหาร';
            badgeColor = 'bg-warning-subtle text-dark border-warning';
            alertMsg = `ออเดอร์ #${orderId} อยู่ในคิวรอดำเนินการ`;
        } else if (status === 'cancelled') {
            bgGradient = 'linear-gradient(135deg, #dc2626, #991b1b)';
            emoji = '❌';
            title = 'ออเดอร์ถูกยกเลิกแล้ว';
            subtitle = 'รายการสั่งซื้อนี้ถูกยกเลิก';
            badgeColor = 'bg-danger-subtle text-danger border-danger';
            alertMsg = `ออเดอร์ #${orderId} ยกเลิกแล้ว หากมีข้อสงสัยสอบถามที่เคาน์เตอร์ได้เลยครับ`;
        }

        modalDiv.innerHTML = `
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content rounded-4 border-0 shadow-lg overflow-hidden text-center">
                    <div style="background: ${bgGradient}; color: white; padding: 28px 20px;">
                        <div style="font-size: 3.5rem; line-height: 1; margin-bottom: 10px;">${emoji}</div>
                        <h3 class="fw-bold m-0" style="font-size: 1.6rem;">${title}</h3>
                        <p class="mb-0 text-white-50 mt-1" style="font-size: 0.95rem;">${subtitle}</p>
                    </div>

                    <div class="modal-body p-4">
                        <div class="badge ${badgeColor} fs-5 px-4 py-2 rounded-pill mb-3 border">
                            ออเดอร์ #${orderId} ${pickup}
                        </div>
                        <div class="p-3 bg-light rounded-3 text-start small mb-3">
                            <strong class="text-secondary d-block mb-1">รายการอาหาร:</strong>
                            <span class="fs-6 text-dark font-monospace">${items}</span>
                        </div>
                        <div class="alert alert-light border mb-0 rounded-3 small">
                            <i class="bi bi-info-circle-fill me-1"></i> ${alertMsg}
                        </div>
                    </div>

                    <div class="modal-footer border-0 p-3 bg-light justify-content-center">
                        <button type="button" class="btn ${status === 'cooking' ? 'btn-primary' : (status === 'completed' ? 'btn-success' : 'btn-secondary')} btn-lg rounded-pill px-5 fw-bold shadow-sm" id="btn-close-food-ready">
                            <i class="bi bi-check-circle-fill me-1"></i> รับทราบแล้ว
                        </button>
                    </div>
                </div>
            </div>
        `;

        document.body.appendChild(modalDiv);

        document.getElementById('btn-close-food-ready').addEventListener('click', () => {
            modalDiv.style.opacity = '0';
            modalDiv.style.transition = 'opacity 0.3s ease';
            setTimeout(() => {
                modalDiv.remove();
            }, 300);
        });

        if ("Notification" in window && Notification.permission === "granted") {
            try {
                new Notification(`${emoji} ${title} TwoFood`, {
                    body: `ออเดอร์ #${orderId}: ${items}`
                });
            } catch (e) {}
        }
    }

    // =========================================================================
    // 5. Customer Order Realtime Polling Engine
    // =========================================================================
    function isUserLoggedIn() {
        const meta = document.querySelector('meta[name="tf-logged-in"]');
        if (meta && meta.getAttribute('content') === '0') return false;
        if (window.TF_LOGGED_IN === false) return false;
        return true;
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
                const notifiedList = getNotifiedStatuses();

                targetList.forEach(order => {
                    const orderId = order.order_id;
                    const status  = order.status;
                    const statusKey = `${orderId}_${status}`;

                    // บันทึก history เฉพาะเมื่อยังไม่เคยบันทึกสถานะนี้มาก่อน
                    if (!notifiedList.includes(statusKey)) {
                        saveNotifHistory(order);
                        addNotifiedStatus(statusKey);

                        window.dispatchEvent(new CustomEvent('tf:orderStatusUpdated', { detail: order }));

                        if (status === 'cooking' || status === 'completed') {
                            playFoodReadySound(status === 'cooking');
                            showOrderStatusModal(order);
                        }
                    }
                });
            })
            .catch(() => {})
            .finally(() => {
                if (timeoutId) clearTimeout(timeoutId);
                isCheckingOrders = false;
            });
    }

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && !orderPollingStopped && isUserLoggedIn()) {
            checkCustomerOrders();
        }
    });

    // Initialize
    document.addEventListener('DOMContentLoaded', () => {
        if (!isUserLoggedIn()) return;
        checkCustomerOrders();
        orderPollTimer = setInterval(checkCustomerOrders, POLL_INTERVAL_MS);
    });

})();
