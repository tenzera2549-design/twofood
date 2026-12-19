/**
 * admin-pickup-alerts.js - ระบบแจ้งเตือนแม่ค้า "ใกล้ถึงเวลาตักอาหาร"
 * TwoFood Kitchen Persistent Alert Engine
 * - แสดงกล่องแจ้งเตือนค้างอยู่ตลอดเวลาจนกว่าแม่ค้าจะกด "ตักเสร็จแล้ว"
 * - มีปุ่ม [✅ ตักเสร็จแล้ว] บนกล่องแจ้งเตือนโดยตรงเพื่อกดเสร็จสิ้นได้ทันที
 * - ไฮไลต์กรอบการ์ดออเดอร์สีทองกระพริบ (.pickup-alert-active)
 * - Polling ตรวจสอบออเดอร์ทุก 15 วินาที (30 วินาทีเมื่อแท็บซ่อน)
 * - Web Audio API สังเคราะห์เสียงเฉพาะตัว (แจ้งเตือนครั้งแรกที่เข้าสู่สถานะตัก)
 * - ป้องกัน XSS 100% โดยใช้ textContent สำหรับข้อมูลลูกค้าและรายการอาหาร
 */

(function () {
    'use strict';

    const SOUND_PLAYED_KEY = 'twofood_pickup_sound_played_ids';
    let pollIntervalTimer = null;
    let audioCtx = null;
    let isAudioUnlocked = false;

    // =========================================================================
    // 1. Audio Engine: เสียงสังเคราะห์เฉพาะสำหรับ "ถึงเวลาตักอาหาร" (Triple Ping)
    // =========================================================================
    function getAudioContext() {
        if (!audioCtx) {
            const AudioContextClass = window.AudioContext || window.webkitAudioContext;
            if (AudioContextClass) {
                audioCtx = new AudioContextClass();
            }
        }
        if (audioCtx && audioCtx.state === 'suspended') {
            audioCtx.resume().catch(() => {});
        }
        return audioCtx;
    }

    function unlockAudio() {
        try {
            const ctx = getAudioContext();
            if (ctx && ctx.state === 'running') {
                isAudioUnlocked = true;
            }
        } catch (e) {}
    }

    document.addEventListener('click', unlockAudio, { once: false });
    document.addEventListener('touchstart', unlockAudio, { once: false });
    document.addEventListener('keydown', unlockAudio, { once: false });

    function playPickupAlertSound() {
        // ตรวจสอบการตั้งค่าปิดเสียงจาก localStorage (ถ้ามี)
        const isSoundMuted = localStorage.getItem('tf_chat_sound_enabled') === '0';
        if (isSoundMuted) return;

        try {
            const ctx = getAudioContext();
            if (!ctx) return;
            const now = ctx.currentTime;

            // โน้ต 1: โทนปลุกเร้า 880Hz (A5)
            const osc1 = ctx.createOscillator();
            const gain1 = ctx.createGain();
            osc1.type = 'triangle';
            osc1.frequency.setValueAtTime(880, now);
            gain1.gain.setValueAtTime(0.001, now);
            gain1.gain.linearRampToValueAtTime(0.35, now + 0.02);
            gain1.gain.exponentialRampToValueAtTime(0.001, now + 0.18);
            osc1.connect(gain1);
            gain1.connect(ctx.destination);
            osc1.start(now);
            osc1.stop(now + 0.2);

            // โน้ต 2: โทนกลาง 1174.66Hz (D6)
            const osc2 = ctx.createOscillator();
            const gain2 = ctx.createGain();
            osc2.type = 'triangle';
            osc2.frequency.setValueAtTime(1174.66, now + 0.12);
            gain2.gain.setValueAtTime(0.001, now + 0.12);
            gain2.gain.linearRampToValueAtTime(0.4, now + 0.14);
            gain2.gain.exponentialRampToValueAtTime(0.001, now + 0.32);
            osc2.connect(gain2);
            gain2.connect(ctx.destination);
            osc2.start(now + 0.12);
            osc2.stop(now + 0.35);

            // โน้ต 3: โทนสูงสดใส 1318.51Hz (E6)
            const osc3 = ctx.createOscillator();
            const gain3 = ctx.createGain();
            osc3.type = 'sine';
            osc3.frequency.setValueAtTime(1318.51, now + 0.24);
            gain3.gain.setValueAtTime(0.001, now + 0.24);
            gain3.gain.linearRampToValueAtTime(0.45, now + 0.26);
            gain3.gain.exponentialRampToValueAtTime(0.001, now + 0.65);
            osc3.connect(gain3);
            gain3.connect(ctx.destination);
            osc3.start(now + 0.24);
            osc3.stop(now + 0.7);
        } catch (err) {
            // ดักจับ error กรณี browser บล็อก autoplay เงียบๆ ไม่ให้หน้าพัง
        }
    }

    window.playPickupAlertSound = playPickupAlertSound;

    // =========================================================================
    // 2. Storage Helpers: บันทึกเฉพาะ ID ที่เคยเล่นเสียงไปแล้ว (เพื่อไม่ให้ส่งเสียงซ้ำทุก 15 วิ)
    // =========================================================================
    function getSoundPlayedIds() {
        try {
            const raw = sessionStorage.getItem(SOUND_PLAYED_KEY);
            return raw ? JSON.parse(raw) : [];
        } catch (e) {
            return [];
        }
    }

    function markSoundAsPlayed(orderId) {
        try {
            const list = getSoundPlayedIds();
            const idInt = parseInt(orderId, 10);
            if (!list.includes(idInt)) {
                list.push(idInt);
                sessionStorage.setItem(SOUND_PLAYED_KEY, JSON.stringify(list));
            }
        } catch (e) {}
    }

    // =========================================================================
    // 3. Persistent Alert UI:
    //    - Mobile (<= 767px): แถบสรุปใบเดียวเหนือเมนูล่าง ขยายดูรายการได้ + จำการปิด
    //    - Desktop (>= 768px): แสดง toast ไม่เกิน 3 ใบ + "และอีก N ออเดอร์"
    // =========================================================================
    const DISMISSED_MAP_KEY = 'twofood_pickup_dismissed_map_v1';
    let isMobileExpanded = false;
    let lastActiveOrders = [];

    function getDismissedMap() {
        try {
            const raw = sessionStorage.getItem(DISMISSED_MAP_KEY);
            const obj = raw ? JSON.parse(raw) : {};
            return (obj && typeof obj === 'object') ? obj : {};
        } catch (e) {
            return {};
        }
    }

    function saveDismissedMap(map) {
        try {
            sessionStorage.setItem(DISMISSED_MAP_KEY, JSON.stringify(map));
        } catch (e) {}
    }

    function isOrderDismissed(order) {
        const map = getDismissedMap();
        const oid = String(order.order_id);
        if (!Object.prototype.hasOwnProperty.call(map, oid)) return false;
        // ถ้าเดิมเคยปิดตอน 'near' แล้วตอนนี้เลยเวลาเป็น 'overdue' ให้กลับมาแจ้งเตือนส่วนใหม่
        if (map[oid] === 'near' && order.state === 'overdue') {
            return false;
        }
        return true;
    }

    function markOrderDismissed(orderId, state) {
        const map = getDismissedMap();
        map[String(orderId)] = state || 'overdue';
        saveDismissedMap(map);
    }

    function dismissAllVisibleOrders() {
        const map = getDismissedMap();
        lastActiveOrders.forEach(o => {
            map[String(o.order_id)] = o.state || 'overdue';
        });
        saveDismissedMap(map);
        isMobileExpanded = false;
        renderAlertsResponsive(lastActiveOrders);
    }

    function injectPickupAlertStyles() {
        if (document.getElementById('pickup-alert-responsive-styles')) return;
        const style = document.createElement('style');
        style.id = 'pickup-alert-responsive-styles';
        style.textContent = `
            #pickup-persistent-container {
                position: fixed;
                top: 72px;
                right: 20px;
                z-index: 100000;
                display: flex;
                flex-direction: column;
                gap: 10px;
                max-width: 390px;
                width: calc(100% - 40px);
                max-height: calc(100vh - 100px);
                overflow-y: auto;
                pointer-events: none;
                padding-bottom: 12px;
            }
            #pickup-mobile-dock {
                display: none;
            }
            @media (max-width: 767px) {
                #pickup-persistent-container {
                    display: none !important;
                }
                #pickup-mobile-dock {
                    position: fixed;
                    left: 10px;
                    right: 10px;
                    bottom: calc(68px + env(safe-area-inset-bottom, 0px));
                    z-index: 9998;
                    display: flex;
                    flex-direction: column;
                    gap: 6px;
                    pointer-events: none;
                    font-family: 'Prompt', sans-serif;
                }
                #pickup-mobile-list-drawer {
                    pointer-events: auto;
                    background: #1e1b4b;
                    color: #fff;
                    border-radius: 14px;
                    border: 1px solid rgba(251,191,36,0.35);
                    box-shadow: 0 10px 28px rgba(0,0,0,0.4);
                    max-height: 50vh;
                    overflow-y: auto;
                    display: none;
                    flex-direction: column;
                }
                #pickup-mobile-list-drawer.is-open {
                    display: flex;
                }
                .pm-drawer-head {
                    position: sticky;
                    top: 0;
                    background: #1e1b4b;
                    padding: 8px 12px;
                    border-bottom: 1px solid rgba(255,255,255,0.12);
                    display: flex;
                    align-items: center;
                    justify-content: space-between;
                    z-index: 2;
                }
                .pm-drawer-row {
                    padding: 8px 10px;
                    border-bottom: 1px solid rgba(255,255,255,0.08);
                    display: flex;
                    align-items: center;
                    gap: 6px;
                    font-size: 0.76rem;
                }
                .pm-drawer-row:last-child { border-bottom: none; }
                .pm-row-info {
                    flex: 1;
                    min-width: 0;
                    display: flex;
                    flex-direction: column;
                    gap: 2px;
                }
                .pm-row-top {
                    display: flex;
                    align-items: center;
                    gap: 5px;
                    white-space: nowrap;
                    overflow: hidden;
                    text-overflow: ellipsis;
                    font-weight: 700;
                    color: #fef3c7;
                }
                .pm-row-menu {
                    white-space: nowrap;
                    overflow: hidden;
                    text-overflow: ellipsis;
                    color: #cbd5e1;
                    font-size: 0.7rem;
                }
                .pm-row-actions {
                    display: flex;
                    align-items: center;
                    gap: 4px;
                    flex-shrink: 0;
                }
                .pm-btn {
                    border: none;
                    border-radius: 999px;
                    font-size: 0.68rem;
                    font-weight: 700;
                    padding: 4px 8px;
                    cursor: pointer;
                    white-space: nowrap;
                }
                #pickup-mobile-summary-bar {
                    pointer-events: auto;
                    width: 100%;
                    max-height: 64px;
                    min-height: 46px;
                    padding: 6px 14px;
                    border-radius: 14px;
                    border: 1.5px solid rgba(251,191,36,0.6);
                    color: #fff;
                    display: flex;
                    align-items: center;
                    justify-content: space-between;
                    gap: 8px;
                    box-shadow: 0 6px 20px rgba(0,0,0,0.35);
                    cursor: pointer;
                    text-align: left;
                }
                #pickup-mobile-summary-bar.has-overdue {
                    background: linear-gradient(135deg, #7f1d1d, #450a0a);
                    border-color: #ef4444;
                }
                #pickup-mobile-summary-bar.only-near {
                    background: linear-gradient(135deg, #78350f, #451a03);
                    border-color: #f59e0b;
                }
                .pm-summary-lines {
                    display: flex;
                    flex-direction: column;
                    gap: 1px;
                    font-size: 0.8rem;
                    font-weight: 700;
                    line-height: 1.25;
                }
            }
        `;
        document.head.appendChild(style);
    }

    function ensureAlertContainer() {
        injectPickupAlertStyles();
        let container = document.getElementById('pickup-persistent-container');
        if (!container) {
            container = document.createElement('div');
            container.id = 'pickup-persistent-container';
            document.body.appendChild(container);
        }
        return container;
    }

    function ensureMobileDock() {
        injectPickupAlertStyles();
        let dock = document.getElementById('pickup-mobile-dock');
        if (!dock) {
            dock = document.createElement('div');
            dock.id = 'pickup-mobile-dock';

            // ปรับระยะ bottom ตามความสูงจริงของแถบเมนูล่าง (เผื่อ safe-area-inset-bottom)
            const bottomNav = document.querySelector('.mobile-bottom-nav');
            if (bottomNav && bottomNav.offsetHeight > 0) {
                dock.style.bottom = `calc(${bottomNav.offsetHeight + 8}px + env(safe-area-inset-bottom, 0px))`;
            }

            const drawer = document.createElement('div');
            drawer.id = 'pickup-mobile-list-drawer';

            const summaryBar = document.createElement('button');
            summaryBar.type = 'button';
            summaryBar.id = 'pickup-mobile-summary-bar';
            summaryBar.addEventListener('click', () => {
                isMobileExpanded = !isMobileExpanded;
                renderMobileDock(lastActiveOrders.filter(o => !isOrderDismissed(o)));
            });

            dock.appendChild(drawer);
            dock.appendChild(summaryBar);
            document.body.appendChild(dock);
        }
        return dock;
    }

    function triggerCompleteOrder(orderId, btnEl, defaultText) {
        btnEl.disabled = true;
        btnEl.textContent = '...';

        if (window.quickUpdateStatus) {
            window.quickUpdateStatus(orderId, 'completed', null);
            return;
        }
        const formData = new FormData();
        formData.append('ajax_update_status', '1');
        formData.append('order_id', orderId);
        formData.append('status', 'completed');
        const csrfMeta = document.querySelector('meta[name="csrf-token"]');
        const token = csrfMeta ? csrfMeta.content : '';
        formData.append('csrf_token', token);

        fetch('admin_orders.php', {
            method: 'POST',
            headers: { 'X-CSRF-Token': token },
            body: formData
        })
        .then(r => r.json())
        .then(res => {
            if (res.success) {
                window.dismissPickupAlert(orderId);
            } else {
                alert('ไม่สามารถอัปเดตสถานะได้: ' + (res.message || ''));
                btnEl.disabled = false;
                btnEl.textContent = defaultText;
            }
        })
        .catch(() => {
            alert('เกิดข้อผิดพลาดในการเชื่อมต่อ');
            btnEl.disabled = false;
            btnEl.textContent = defaultText;
        });
    }

    function scrollToOrderCard(orderId) {
        const card = document.getElementById('order-card-' + orderId);
        if (card) {
            card.scrollIntoView({ behavior: 'smooth', block: 'center' });
            card.style.outline = '3px solid #f59e0b';
            setTimeout(() => { card.style.outline = 'none'; }, 1500);
        }
    }

    function renderMobileDock(visibleOrders) {
        const dock = ensureMobileDock();
        const drawer = document.getElementById('pickup-mobile-list-drawer');
        const summaryBar = document.getElementById('pickup-mobile-summary-bar');
        if (!dock || !drawer || !summaryBar) return;

        if (!visibleOrders || visibleOrders.length === 0) {
            dock.style.display = 'none';
            isMobileExpanded = false;
            return;
        }
        dock.style.display = '';

        const overdueCount = visibleOrders.filter(o => o.state === 'overdue').length;
        const nearCount = visibleOrders.length - overdueCount;

        summaryBar.className = overdueCount > 0 ? 'has-overdue' : 'only-near';
        summaryBar.textContent = '';

        const linesWrap = document.createElement('div');
        linesWrap.className = 'pm-summary-lines';
        if (overdueCount > 0) {
            const l1 = document.createElement('div');
            l1.textContent = `⚠ เลยเวลารับ ${overdueCount} ออเดอร์`;
            linesWrap.appendChild(l1);
        }
        if (nearCount > 0) {
            const l2 = document.createElement('div');
            l2.textContent = `🍚 ถึงเวลาตัก ${nearCount} ออเดอร์`;
            linesWrap.appendChild(l2);
        }
        const chevron = document.createElement('span');
        chevron.style.cssText = 'font-size:0.78rem; font-weight:800; color:#fde68a; flex-shrink:0;';
        chevron.textContent = isMobileExpanded ? '▼ ย่อ' : '▲ ดูรายการ';
        summaryBar.appendChild(linesWrap);
        summaryBar.appendChild(chevron);

        // สร้างรายการภายใน drawer (ใช้ textContent ทั้งหมด)
        drawer.textContent = '';
        if (isMobileExpanded) {
            drawer.classList.add('is-open');

            const head = document.createElement('div');
            head.className = 'pm-drawer-head';
            const headTitle = document.createElement('span');
            headTitle.style.cssText = 'font-size:0.78rem; font-weight:800; color:#fde68a;';
            headTitle.textContent = `รายการแจ้งเตือน (${visibleOrders.length})`;

            const closeAllBtn = document.createElement('button');
            closeAllBtn.type = 'button';
            closeAllBtn.className = 'pm-btn';
            closeAllBtn.style.cssText = 'background:rgba(255,255,255,0.16); color:#fff;';
            closeAllBtn.textContent = 'ปิดทั้งหมด';
            closeAllBtn.addEventListener('click', (e) => {
                e.stopPropagation();
                dismissAllVisibleOrders();
            });
            head.appendChild(headTitle);
            head.appendChild(closeAllBtn);
            drawer.appendChild(head);

            visibleOrders.forEach(order => {
                const row = document.createElement('div');
                row.className = 'pm-drawer-row';

                const info = document.createElement('div');
                info.className = 'pm-row-info';

                const topLine = document.createElement('div');
                topLine.className = 'pm-row-top';
                topLine.textContent = `${order.state === 'overdue' ? '⚠️' : '🍚'} #${order.order_id} ${order.customer_name || ''} • ${order.pickup_time || ''} น.`;

                const menuLine = document.createElement('div');
                menuLine.className = 'pm-row-menu';
                menuLine.textContent = order.food_items || '';

                info.appendChild(topLine);
                info.appendChild(menuLine);

                const acts = document.createElement('div');
                acts.className = 'pm-row-actions';

                const goBtn = document.createElement('button');
                goBtn.type = 'button';
                goBtn.className = 'pm-btn';
                goBtn.style.cssText = 'background:rgba(255,255,255,0.16); color:#fff;';
                goBtn.textContent = 'เลื่อนไปดู';
                goBtn.addEventListener('click', (e) => {
                    e.stopPropagation();
                    isMobileExpanded = false;
                    renderMobileDock(lastActiveOrders.filter(o => !isOrderDismissed(o)));
                    scrollToOrderCard(order.order_id);
                });

                const doneBtn = document.createElement('button');
                doneBtn.type = 'button';
                doneBtn.className = 'pm-btn';
                doneBtn.style.cssText = 'background:#10b981; color:#fff;';
                doneBtn.textContent = 'ตักเสร็จแล้ว';
                doneBtn.addEventListener('click', (e) => {
                    e.stopPropagation();
                    triggerCompleteOrder(order.order_id, doneBtn, 'ตักเสร็จแล้ว');
                });

                const closeBtn = document.createElement('button');
                closeBtn.type = 'button';
                closeBtn.className = 'pm-btn';
                closeBtn.style.cssText = 'background:transparent; color:#cbd5e1; padding:4px 6px;';
                closeBtn.textContent = '✕';
                closeBtn.title = 'ปิดรายการนี้';
                closeBtn.addEventListener('click', (e) => {
                    e.stopPropagation();
                    markOrderDismissed(order.order_id, order.state);
                    renderAlertsResponsive(lastActiveOrders);
                });

                acts.appendChild(goBtn);
                acts.appendChild(doneBtn);
                acts.appendChild(closeBtn);
                row.appendChild(info);
                row.appendChild(acts);
                drawer.appendChild(row);
            });
        } else {
            drawer.classList.remove('is-open');
        }
    }

    /**
     * สั่งปิด/ลบการแจ้งเตือนของออเดอร์นี้ทันที (เมื่อแม่ค้ากดเสร็จแล้ว)
     */
    window.dismissPickupAlert = function (orderId) {
        const itemEl = document.getElementById('pickup-alert-item-' + orderId);
        if (itemEl) {
            itemEl.style.transition = 'all 0.35s ease';
            itemEl.style.opacity = '0';
            itemEl.style.transform = 'translateX(100%) scale(0.9)';
            setTimeout(() => {
                if (itemEl && itemEl.parentNode) {
                    itemEl.remove();
                }
            }, 350);
        }

        lastActiveOrders = lastActiveOrders.filter(o => String(o.order_id) !== String(orderId));
        renderMobileDock(lastActiveOrders.filter(o => !isOrderDismissed(o)));

        // ลบไฮไลต์กรอบบนการ์ดออเดอร์
        const card = document.getElementById('order-card-' + orderId);
        if (card) {
            card.classList.remove('pickup-alert-active');
            const alertBadge = card.querySelector('.badge-pickup-alert');
            if (alertBadge) alertBadge.remove();
        }
    };

    /**
     * แสดงหรืออัปเดตกล่องแจ้งเตือนบน Desktop (สูงสุด 3 ใบ + "และอีก N ออเดอร์")
     */
    function renderPersistentAlertItem(order) {
        const container = ensureAlertContainer();
        const itemId = 'pickup-alert-item-' + order.order_id;
        let itemEl = document.getElementById(itemId);

        const isOverdue = (order.state === 'overdue');
        const borderCol = isOverdue ? '#ef4444' : '#f59e0b';
        const bgGrad = isOverdue
            ? 'linear-gradient(135deg, #450a0a, #1f0404)'
            : 'linear-gradient(135deg, #451a03, #1c0a00)';

        if (!itemEl) {
            itemEl = document.createElement('div');
            itemEl.id = itemId;
            itemEl.className = 'pickup-alert-item-box';
            itemEl.style.cssText = `
                pointer-events: auto;
                background: ${bgGrad};
                color: #ffffff;
                border-left: 6px solid ${borderCol};
                border-top: 1px solid rgba(255,255,255,0.1);
                border-right: 1px solid rgba(255,255,255,0.1);
                border-bottom: 1px solid rgba(255,255,255,0.1);
                padding: 14px 16px;
                border-radius: 16px;
                box-shadow: 0 15px 35px rgba(0,0,0,0.45);
                font-family: 'Prompt', sans-serif;
                transition: all 0.3s ease;
            `;
            container.appendChild(itemEl);
        } else {
            itemEl.style.background = bgGrad;
            itemEl.style.borderLeftColor = borderCol;
        }

        itemEl.textContent = '';

        const headerRow = document.createElement('div');
        headerRow.style.cssText = 'display:flex; align-items:center; justify-content:space-between; margin-bottom:6px; gap:6px;';

        const titleSpan = document.createElement('span');
        titleSpan.style.cssText = `font-weight:800; font-size:0.95rem; display:flex; align-items:center; gap:6px; color:${isOverdue ? '#fca5a5' : '#fbbf24'};`;
        titleSpan.textContent = isOverdue ? '⚠️ เลยเวลารับแล้ว!' : '🍲 ถึงเวลาตักอาหารแล้ว!';

        const rightMeta = document.createElement('div');
        rightMeta.style.cssText = 'display:flex; align-items:center; gap:6px;';

        const timeBadge = document.createElement('span');
        timeBadge.style.cssText = `background:${borderCol}; color:#1e1b4b; font-size:0.75rem; padding:2px 8px; border-radius:12px; font-weight:800;`;
        timeBadge.textContent = 'เวลารับ ' + order.pickup_time + ' น.';

        const closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.style.cssText = 'background:transparent; border:none; color:rgba(255,255,255,0.65); font-size:0.85rem; cursor:pointer; padding:0 4px;';
        closeBtn.textContent = '✕';
        closeBtn.title = 'ปิดแจ้งเตือนนี้';
        closeBtn.addEventListener('click', () => {
            markOrderDismissed(order.order_id, order.state);
            renderAlertsResponsive(lastActiveOrders);
        });

        rightMeta.appendChild(timeBadge);
        rightMeta.appendChild(closeBtn);
        headerRow.appendChild(titleSpan);
        headerRow.appendChild(rightMeta);
        itemEl.appendChild(headerRow);

        const orderInfo = document.createElement('div');
        orderInfo.style.cssText = 'font-size:0.92rem; font-weight:700; color:#fef3c7; margin-bottom:4px;';
        orderInfo.textContent = 'ออเดอร์ #' + order.order_id + ' — คุณ ' + (order.customer_name || '');
        itemEl.appendChild(orderInfo);

        const foodList = document.createElement('div');
        foodList.style.cssText = 'font-size:0.82rem; color:#fde68a; line-height:1.4; margin-bottom:10px; padding:6px 10px; background:rgba(0,0,0,0.3); border-radius:8px;';
        foodList.textContent = 'เมนู: ' + (order.food_items || '');
        itemEl.appendChild(foodList);

        const actionRow = document.createElement('div');
        actionRow.style.cssText = 'display:flex; align-items:center; gap:8px; justify-content:flex-end;';

        const scrollBtn = document.createElement('button');
        scrollBtn.type = 'button';
        scrollBtn.style.cssText = 'background:rgba(255,255,255,0.15); border:1px solid rgba(255,255,255,0.25); color:#ffffff; font-size:0.75rem; font-weight:700; padding:6px 12px; border-radius:999px; cursor:pointer; font-family:"Prompt",sans-serif;';
        scrollBtn.textContent = '🔍 เลื่อนไปดู';
        scrollBtn.addEventListener('click', () => scrollToOrderCard(order.order_id));

        const completeBtn = document.createElement('button');
        completeBtn.type = 'button';
        completeBtn.style.cssText = 'background:linear-gradient(135deg, #10b981, #059669); border:none; color:#ffffff; font-size:0.8rem; font-weight:800; padding:6px 16px; border-radius:999px; cursor:pointer; box-shadow:0 3px 10px rgba(16,185,129,0.4); font-family:"Prompt",sans-serif;';
        completeBtn.textContent = '✓ ตักเสร็จแล้ว';
        completeBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            triggerCompleteOrder(order.order_id, completeBtn, '✓ ตักเสร็จแล้ว');
        });

        actionRow.appendChild(scrollBtn);
        actionRow.appendChild(completeBtn);
        itemEl.appendChild(actionRow);
    }

    function renderDesktopToasts(visibleOrders) {
        const container = ensureAlertContainer();
        const capped = visibleOrders.slice(0, 3);
        const cappedIds = new Set(capped.map(o => String(o.order_id)));

        container.querySelectorAll('.pickup-alert-item-box').forEach(el => {
            const m = el.id.match(/pickup-alert-item-(\d+)/);
            if (!m || !cappedIds.has(m[1])) {
                el.remove();
            }
        });

        capped.forEach(ord => renderPersistentAlertItem(ord));

        let moreEl = document.getElementById('pickup-desktop-more-badge');
        const extraCount = visibleOrders.length - capped.length;
        if (extraCount > 0) {
            if (!moreEl) {
                moreEl = document.createElement('div');
                moreEl.id = 'pickup-desktop-more-badge';
                moreEl.style.cssText = 'pointer-events:auto; background:#1e1b4b; color:#fde68a; border:1px solid rgba(251,191,36,0.45); border-radius:999px; padding:6px 14px; font-size:0.8rem; font-weight:700; text-align:center; box-shadow:0 6px 18px rgba(0,0,0,0.3); font-family:"Prompt",sans-serif;';
            }
            moreEl.textContent = `และอีก ${extraCount} ออเดอร์`;
            container.appendChild(moreEl);
        } else if (moreEl) {
            moreEl.remove();
        }
    }

    function renderAlertsResponsive(activeOrders) {
        const visibleOrders = activeOrders.filter(o => !isOrderDismissed(o));
        renderDesktopToasts(visibleOrders);
        renderMobileDock(visibleOrders);
    }

    // =========================================================================
    // 4. Update Order Card Badges & Highlight: อัปเดตการ์ดออเดอร์ในหน้าเว็บ
    // =========================================================================
    function updateOrderCardBadges(cardStates) {
        const cards = document.querySelectorAll('.order-row-card');
        cards.forEach(card => {
            const cardId = card.id || '';
            const match = cardId.match(/order-card-(\d+)/);
            if (!match) return;

            const orderId = match[1];
            const stateInfo = cardStates ? cardStates[orderId] : null;

            const headerStrip = card.querySelector('.order-header-strip .d-flex');
            let badgeEl = card.querySelector('.badge-pickup-alert');

            if (stateInfo) {
                // เพิ่มคลาสไฮไลต์กรอบกระพริบให้กับการ์ด
                card.classList.add('pickup-alert-active');

                if (!badgeEl && headerStrip) {
                    badgeEl = document.createElement('span');
                    badgeEl.className = 'badge-pickup-alert';
                    headerStrip.appendChild(badgeEl);
                }

                if (badgeEl) {
                    badgeEl.style.display = 'inline-flex';
                    badgeEl.style.alignItems = 'center';
                    badgeEl.style.gap = '4px';
                    badgeEl.style.fontSize = '0.78rem';
                    badgeEl.style.fontWeight = '800';
                    badgeEl.style.padding = '4px 10px';
                    badgeEl.style.borderRadius = '999px';
                    badgeEl.style.animation = 'pulseAlert 2s infinite ease-in-out';

                    if (stateInfo.state === 'overdue') {
                        badgeEl.className = 'badge-pickup-alert badge-pickup-overdue';
                        badgeEl.style.background = '#fee2e2';
                        badgeEl.style.color = '#b91c1c';
                        badgeEl.style.border = '1px solid #f87171';
                        badgeEl.textContent = '⚠️ ' + stateInfo.label;
                    } else {
                        badgeEl.className = 'badge-pickup-alert badge-pickup-near';
                        badgeEl.style.background = '#fef3c7';
                        badgeEl.style.color = '#92400e';
                        badgeEl.style.border = '1px solid #fbbf24';
                        badgeEl.textContent = '🍲 ' + stateInfo.label;
                    }
                }
            } else {
                // ลบคลาสไฮไลต์และป้ายเตือนหากไม่อยู่ในสถานะเตือนแล้ว
                card.classList.remove('pickup-alert-active');
                if (badgeEl) {
                    badgeEl.remove();
                }
            }
        });
    }

    // =========================================================================
    // 5. Polling Engine: ดึงข้อมูลจาก api_pickup_alerts.php ทุก 15s (30s เมื่อซ่อนแท็บ)
    // =========================================================================
    async function checkPickupAlerts() {
        try {
            const res = await fetch('api_pickup_alerts.php', { cache: 'no-store' });
            if (!res.ok) return;

            const data = await res.json();
            if (!data || !data.success) return;

            const activeOrders = Array.isArray(data.orders) ? data.orders : [];
            const activeIds = activeOrders.map(o => String(o.order_id));

            // 1. อัปเดตป้ายสถานะและกรอบสีทองบนการ์ดออเดอร์ทั้งหมด
            updateOrderCardBadges(data.card_states || {});

            // 2. อัปเดตกล่องแจ้งเตือน (Desktop สูงสุด 3 ใบ / Mobile แถบสรุปใบเดียว)
            lastActiveOrders = activeOrders;
            renderAlertsResponsive(activeOrders);

            // 3. ตรวจสอบว่าเคยส่งเสียงให้ออเดอร์นี้หรือยัง
            const soundPlayedList = getSoundPlayedIds();
            let shouldPlayChime = false;

            activeOrders.forEach(ord => {
                const idInt = parseInt(ord.order_id, 10);
                if (!soundPlayedList.includes(idInt)) {
                    shouldPlayChime = true;
                    markSoundAsPlayed(idInt);
                }
            });

            // 4. ส่งเสียงเตือนเฉพาะเมื่อมีออเดอร์ใหม่ก้าวเข้าสู่สถานะตัก
            if (shouldPlayChime) {
                playPickupAlertSound();
            }

        } catch (e) {
            // ดักจับ error ไม่ให้ขัดจังหวะหน้าเว็บ
        }
    }

    function schedulePolling() {
        if (pollIntervalTimer) {
            clearInterval(pollIntervalTimer);
        }
        const delay = document.hidden ? 30000 : 15000;
        pollIntervalTimer = setInterval(checkPickupAlerts, delay);
    }

    document.addEventListener('visibilitychange', () => {
        schedulePolling();
        if (!document.hidden) {
            checkPickupAlerts();
        }
    });

    document.addEventListener('DOMContentLoaded', () => {
        checkPickupAlerts();
        schedulePolling();
    });

})();
