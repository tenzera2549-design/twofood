/**
 * supabase-realtime.js - ระบบ Real-time Update สำหรับ TwoFood (ใช้ Supabase Realtime)
 * ติดตามตาราง: foods, store_settings, store_announcements
 * - ป้องกันการ Subscribe ซ้ำ และยกเลิก Subscription เมื่อออกจากหน้า
 * - รองรับ Reconnect + ซิงค์ข้อมูลล่าสุดเมื่ออินเทอร์เน็ตกลับมาเชื่อมต่อ
 * - ห้ามใช้หรือเปิดเผย Service Role Key ใน Frontend เด็ดขาด
 */
(function () {
    'use strict';

    if (window.TwoFoodRealtime && window.TwoFoodRealtime._initialized) {
        return;
    }

    const cfg = window.TWOFOOD_REALTIME_CONFIG || {};
    const NOTIF_HISTORY_KEY = 'twofood_notif_history';
    const NOTIF_UNREAD_KEY  = 'twofood_notif_unread';
    const SEEN_ANN_KEY      = 'twofood_seen_announcement_ids';

    const state = {
        storeOpen: typeof cfg.initialStoreOpen === 'boolean' ? cfg.initialStoreOpen : true,
        closeMessage: cfg.initialCloseMessage || 'กรุณารอร้านเปิดให้บริการอีกครั้ง',
        foodsMap: new Map(),
        seenAnnouncementIds: new Set(),
        wasDisconnected: false,
        isSyncing: false,
        hasInitializedStoreDom: false,
        lastStoreOpen: typeof cfg.initialStoreOpen === 'boolean' ? cfg.initialStoreOpen : true,
    };

    try {
        const savedSeen = JSON.parse(sessionStorage.getItem(SEEN_ANN_KEY) || '[]');
        if (Array.isArray(savedSeen)) {
            savedSeen.forEach(id => state.seenAnnouncementIds.add(Number(id)));
        }
    } catch (e) {}

    let supabaseClient = null;
    let activeChannel  = null;

    function escapeHtml(str) {
        if (str === null || str === undefined) return '';
        const d = document.createElement('div');
        d.textContent = String(str);
        return d.innerHTML;
    }

    function resolveFoodImg(food) {
        if (food && food.image_url) return food.image_url;
        const img = food ? food.image : '';
        const placeholder = cfg.placeholderImg || 'https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=500&auto=format&fit=crop';
        if (!img) return placeholder;
        if (String(img).startsWith('http://') || String(img).startsWith('https://')) return img;
        const file = String(img).split('/').pop();
        const base = (cfg.foodImgBase || 'uploads').replace(/\/+$/, '');
        return base + '/' + encodeURIComponent(file);
    }

    function persistSeenAnnouncement(id) {
        const numId = Number(id);
        if (!numId) return;
        state.seenAnnouncementIds.add(numId);
        try {
            const arr = Array.from(state.seenAnnouncementIds).slice(-50);
            sessionStorage.setItem(SEEN_ANN_KEY, JSON.stringify(arr));
        } catch (e) {}
    }

    function pushAnnouncementNotification(ann, showToast = true) {
        if (!ann || !ann.id || ann.is_active === false) return;
        const annId = Number(ann.id);
        if (state.seenAnnouncementIds.has(annId)) return;
        persistSeenAnnouncement(annId);

        // บันทึกลงกระดิ่งแจ้งเตือนของลูกค้า
        try {
            const history = JSON.parse(localStorage.getItem(NOTIF_HISTORY_KEY) || '[]');
            const exists = history.some(h => h && Number(h.announcement_id) === annId);
            if (!exists) {
                const now = new Date();
                const timeStr = now.getHours().toString().padStart(2, '0') + ':' + now.getMinutes().toString().padStart(2, '0') + ' น.';
                history.push({
                    announcement_id: annId,
                    order_id: 'ประกาศ',
                    status: 'announcement',
                    title: ann.title || 'ประกาศจากร้าน',
                    items: (ann.title ? ann.title + ': ' : '') + (ann.message || ''),
                    time: timeStr,
                });
                if (history.length > 25) history.shift();
                localStorage.setItem(NOTIF_HISTORY_KEY, JSON.stringify(history));

                const prevUnread = parseInt(localStorage.getItem(NOTIF_UNREAD_KEY) || '0', 10) || 0;
                localStorage.setItem(NOTIF_UNREAD_KEY, String(prevUnread + 1));

                document.querySelectorAll('#notif-unread-dot, #mobile-notif-dot').forEach(dot => {
                    dot.textContent = String(prevUnread + 1);
                    dot.style.display = 'inline-block';
                });
                if (typeof window.updateNotifDot === 'function') {
                    window.updateNotifDot();
                }
            }
        } catch (e) {}

        if (showToast) {
            showAnnouncementToast(ann);
        }

        window.dispatchEvent(new CustomEvent('tf:realtimeAnnouncement', { detail: ann }));
    }

    function showAnnouncementToast(ann) {
        const level = ann.level || 'info';
        const palette = {
            urgent:  { bg: 'linear-gradient(135deg, #dc2626, #b91c1c)', icon: '🚨' },
            warning: { bg: 'linear-gradient(135deg, #f59e0b, #d97706)', icon: '⚠️' },
            promo:   { bg: 'linear-gradient(135deg, #ec4899, #db2777)', icon: '🎉' },
            info:    { bg: 'linear-gradient(135deg, #7c3aed, #6d28d9)', icon: '📢' },
        };
        const style = palette[level] || palette.info;

        let container = document.getElementById('tf-realtime-toast-container');
        if (!container) {
            container = document.createElement('div');
            container.id = 'tf-realtime-toast-container';
            container.style.cssText = 'position:fixed;top:18px;right:18px;z-index:10050;display:flex;flex-direction:column;gap:10px;max-width:360px;width:calc(100vw - 36px);pointer-events:none;';
            document.body.appendChild(container);
        }

        const toast = document.createElement('div');
        toast.style.cssText = `pointer-events:auto;background:${style.bg};color:#fff;border-radius:16px;padding:14px 16px;box-shadow:0 14px 35px rgba(15,23,42,0.28);font-family:'Prompt',sans-serif;animation:tfToastIn 0.25s ease;`;
        toast.innerHTML = `
            <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:10px;">
                <div style="min-width:0;">
                    <div style="font-weight:800;font-size:0.92rem;margin-bottom:3px;">${style.icon} ${escapeHtml(ann.title || 'ประกาศจากร้าน')}</div>
                    <div style="font-size:0.82rem;opacity:0.95;line-height:1.45;word-break:break-word;">${escapeHtml(ann.message || '')}</div>
                </div>
                <button type="button" aria-label="ปิด" style="background:rgba(255,255,255,0.2);border:none;color:#fff;border-radius:50%;width:26px;height:26px;flex-shrink:0;cursor:pointer;font-weight:700;">×</button>
            </div>
        `;
        toast.querySelector('button').addEventListener('click', () => toast.remove());
        container.appendChild(toast);

        setTimeout(() => {
            if (toast.parentNode) {
                toast.style.transition = 'opacity 0.3s ease';
                toast.style.opacity = '0';
                setTimeout(() => toast.remove(), 320);
            }
        }, 9000);
    }

    function applyStoreStatusToDom(fromRealtimeEvent = false) {
        const isOpen = !!state.storeOpen;
        const msg    = state.closeMessage || 'ขณะนี้ร้านปิดให้บริการชั่วคราว กรุณากลับมาสั่งใหม่อีกครั้ง';
        const statusChanged = state.hasInitializedStoreDom && (state.lastStoreOpen !== isOpen);
        state.hasInitializedStoreDom = true;
        state.lastStoreOpen = isOpen;

        document.querySelectorAll('.tf-rt-store-closed-banner').forEach(el => {
            el.style.display = isOpen ? 'none' : 'flex';
            const msgEl = el.querySelector('.tf-rt-store-closed-msg');
            if (msgEl) msgEl.textContent = msg;
        });

        document.querySelectorAll('.tf-rt-store-open-banner').forEach(el => {
            el.style.display = (isOpen && (fromRealtimeEvent || statusChanged)) ? 'flex' : 'none';
        });

        document.querySelectorAll('.tf-rt-order-btn').forEach(btn => {
            if (!btn.dataset.openBg && btn.style.background && !btn.hasAttribute('disabled')) {
                btn.dataset.openBg = btn.style.background;
            }
            if (isOpen) {
                btn.removeAttribute('disabled');
                btn.classList.remove('btn-disabled');
                btn.style.background = btn.dataset.openBg || '';
                btn.style.color = btn.dataset.openBg ? '#ffffff' : '';
                btn.style.cursor = 'pointer';
                const openHtml = btn.dataset.openHtml || (btn.classList.contains('mobile-add-btn')
                    ? '<i class="bi bi-cart-plus-fill"></i> สั่งซื้อ'
                    : '<i class="bi bi-cart-plus-fill"></i> เพิ่มลงตะกร้า');
                btn.innerHTML = openHtml;
            } else {
                if (!btn.dataset.openHtml && !btn.hasAttribute('disabled')) {
                    btn.dataset.openHtml = btn.innerHTML;
                }
                btn.setAttribute('disabled', 'disabled');
                btn.classList.add('btn-disabled');
                btn.style.background = '#cbd5e1';
                btn.style.color = '#64748b';
                btn.style.cursor = 'not-allowed';
                btn.innerHTML = btn.classList.contains('mobile-add-btn')
                    ? '<i class="bi bi-lock-fill"></i> ร้านปิด'
                    : '<i class="bi bi-lock-fill"></i> ร้านปิดชั่วคราว';
            }
        });

        document.querySelectorAll('.tf-rt-sidebar-checkout-btn').forEach(btn => {
            if (isOpen) {
                btn.classList.remove('btn-disabled');
                btn.setAttribute('href', 'cart.php');
                btn.style.background = '';
                btn.style.color = '';
                btn.style.cursor = 'pointer';
                btn.style.pointerEvents = '';
                btn.innerHTML = '<i class="bi bi-cart-check-fill me-1"></i><span>สั่งซื้อเลย →</span>';
            } else {
                btn.classList.add('btn-disabled');
                btn.setAttribute('href', 'javascript:void(0);');
                btn.style.background = '#cbd5e1';
                btn.style.color = '#64748b';
                btn.style.cursor = 'not-allowed';
                btn.style.pointerEvents = 'none';
                btn.innerHTML = '<i class="bi bi-lock-fill me-1"></i><span>ร้านปิดชั่วคราว</span>';
            }
        });

        if (fromRealtimeEvent && statusChanged) {
            showAnnouncementToast({
                id: 'store_' + Date.now(),
                title: isOpen ? 'ร้านเปิดให้บริการแล้ว' : 'ขณะนี้ร้านปิดให้บริการชั่วคราว',
                message: isOpen ? 'สามารถเลือกเมนูและสั่งอาหารได้ตามปกติครับ' : msg,
                level: isOpen ? 'promo' : 'urgent',
            });
        }

        window.dispatchEvent(new CustomEvent('tf:realtimeStoreUpdated', {
            detail: { is_open: isOpen, close_message: msg, status_changed: statusChanged }
        }));
    }

    function handleStoreSettingChange(payload) {
        const row = payload.new || payload.old;
        if (!row || !row.setting_key) return;
        if (row.setting_key === 'store_is_open') {
            const val = String(row.setting_value || '').trim().toLowerCase();
            state.storeOpen = !['0', 'false', 'closed', 'off'].includes(val);
        } else if (row.setting_key === 'store_close_message' && String(row.setting_value || '').trim() !== '') {
            state.closeMessage = String(row.setting_value).trim();
        }
        applyStoreStatusToDom(true);
    }

    function handleFoodChange(payload) {
        const eventType = payload.eventType;
        const row = payload.new && Object.keys(payload.new).length ? payload.new : payload.old;
        if (!row || !row.food_id) return;

        const foodId = Number(row.food_id);
        if (eventType === 'DELETE') {
            state.foodsMap.delete(foodId);
        } else {
            const existing = state.foodsMap.get(foodId) || {};
            const merged = Object.assign({}, existing, payload.new);
            merged.food_id      = foodId;
            merged.price        = Number(merged.price || 0);
            merged.original_price = merged.original_price !== null && merged.original_price !== undefined ? Number(merged.original_price) : null;
            merged.is_available = merged.is_available === undefined || merged.is_available === null ? 1 : Number(merged.is_available);
            if (!merged.image_url || (payload.new && existing.image !== payload.new.image)) {
                merged.image_url = resolveFoodImg(merged);
            }
            state.foodsMap.set(foodId, merged);
        }

        window.dispatchEvent(new CustomEvent('tf:realtimeFoodsUpdated', {
            detail: {
                eventType,
                food: eventType === 'DELETE' ? { food_id: foodId } : state.foodsMap.get(foodId),
                foods: Array.from(state.foodsMap.values())
            }
        }));
    }

    async function syncLatestStateFromServer() {
        if (state.isSyncing) return;
        state.isSyncing = true;
        try {
            const res = await fetch('api_realtime_state.php', { cache: 'no-store' });
            if (!res.ok) return;
            const data = await res.json();
            if (!data || !data.success) return;

            if (data.store) {
                state.storeOpen = !!data.store.is_open;
                if (data.store.close_message) {
                    state.closeMessage = data.store.close_message;
                }
                applyStoreStatusToDom(true);
            }

            if (Array.isArray(data.foods)) {
                state.foodsMap.clear();
                data.foods.forEach(f => {
                    state.foodsMap.set(Number(f.food_id), f);
                });
                window.dispatchEvent(new CustomEvent('tf:realtimeFoodsUpdated', {
                    detail: { eventType: 'SYNC', food: null, foods: data.foods }
                }));
            }

            if (Array.isArray(data.announcements)) {
                // แสดงประกาศใหม่ที่เพิ่งเข้ามาขณะหลุดการเชื่อมต่อ (ล่าสุด 1 รายการแบบไม่ซ้ำ)
                data.announcements.slice().reverse().forEach(ann => {
                    pushAnnouncementNotification(ann, true);
                });
            }
        } catch (e) {
            // ignore transient network errors
        } finally {
            state.isSyncing = false;
        }
    }

    function cleanupChannel() {
        if (supabaseClient && activeChannel) {
            try {
                supabaseClient.removeChannel(activeChannel);
            } catch (e) {}
            activeChannel = null;
        }
    }

    function startRealtimeSubscription() {
        if (!cfg.enabled || !cfg.url || !cfg.anonKey) return;
        if (activeChannel) return; // ป้องกันการ Subscribe ซ้ำ
        if (!window.supabase || typeof window.supabase.createClient !== 'function') return;

        supabaseClient = supabaseClient || window.supabase.createClient(cfg.url, cfg.anonKey, {
            auth: { persistSession: false, autoRefreshToken: false }
        });

        const userMeta = document.querySelector('meta[name="tf-user-id"]');
        const currentUserId = Number(cfg.userId || (userMeta ? userMeta.getAttribute('content') : 0) || 0);

        const ch = supabaseClient
            .channel('twofood-public-realtime')
            .on('postgres_changes', { event: '*', schema: 'public', table: 'foods' }, handleFoodChange)
            .on('postgres_changes', { event: '*', schema: 'public', table: 'store_settings' }, handleStoreSettingChange)
            .on('postgres_changes', { event: 'INSERT', schema: 'public', table: 'store_announcements' }, (payload) => {
                if (payload && payload.new) {
                    pushAnnouncementNotification(payload.new, true);
                }
            });

        if (currentUserId > 0) {
            ch.on('postgres_changes', {
                event: '*',
                schema: 'public',
                table: 'order_status_events',
                filter: 'user_id=eq.' + currentUserId
            }, (payload) => {
                const row = payload && payload.new ? payload.new : null;
                if (!row || Number(row.user_id) !== currentUserId) return;
                window.dispatchEvent(new CustomEvent('tf:realtimeOrderStatusChanged', { detail: row }));
            });
        }

        activeChannel = ch.subscribe((status) => {
            if (status === 'CHANNEL_ERROR' || status === 'TIMED_OUT' || status === 'CLOSED') {
                state.wasDisconnected = true;
            } else if (status === 'SUBSCRIBED') {
                if (state.wasDisconnected) {
                    state.wasDisconnected = false;
                    syncLatestStateFromServer();
                    window.dispatchEvent(new CustomEvent('tf:realtimeReconnected'));
                }
            }
        });
    }

    // บันทึกประกาศเริ่มต้นที่มีอยู่แล้วเป็น seen ตอนโหลดหน้า เพื่อไม่เด้งซ้ำ
    if (Array.isArray(cfg.initialAnnouncements)) {
        cfg.initialAnnouncements.forEach(ann => {
            if (ann && ann.id) persistSeenAnnouncement(ann.id);
        });
    }
    if (Array.isArray(cfg.initialFoods)) {
        cfg.initialFoods.forEach(f => {
            if (f && f.food_id) state.foodsMap.set(Number(f.food_id), f);
        });
    }

    window.addEventListener('online', () => {
        syncLatestStateFromServer();
        if (!activeChannel) startRealtimeSubscription();
    });

    window.addEventListener('pagehide', cleanupChannel);
    window.addEventListener('beforeunload', cleanupChannel);

    document.addEventListener('DOMContentLoaded', () => {
        applyStoreStatusToDom(false);
        startRealtimeSubscription();
    });

    window.TwoFoodRealtime = {
        _initialized: true,
        state,
        syncNow: syncLatestStateFromServer,
        cleanup: cleanupChannel,
        resolveFoodImg,
    };
})();
