/**
 * chat.js - สคริปต์ระบบแชท TwoFood (ความปลอดภัยสูง ป้องกัน XSS, รองรับแชทออเดอร์ และห้องติดต่อร้านทั่วไป)
 */

(function () {
    let currentChatType = 'order'; // 'order' หรือ 'general'
    let activeOrderId = null;
    let activeCustomerId = null; // สำหรับ admin เมื่อตอบลูกค้าแต่ละคน
    let chatPollTimer = null;
    let unreadPollTimer = null;
    let isSending = false;

    // Helper ดึง CSRF Token จากหน้าเว็บ
    function getCsrfToken() {
        if (window.CSRF_TOKEN) return window.CSRF_TOKEN;
        const meta = document.querySelector('meta[name="csrf-token"]');
        if (meta && meta.content) return meta.content;
        const input = document.querySelector('input[name="csrf_token"]');
        if (input && input.value) return input.value;
        return '';
    }

    // สร้างโครงสร้างหน้าต่างแชท (Chat Drawer Markup) อัตโนมัติหากยังไม่มีใน DOM
    function ensureChatMarkup() {
        if (document.getElementById('tf-chat-drawer')) return;

        const html = `
            <div class="tf-chat-backdrop" id="tf-chat-backdrop" onclick="closeChat()"></div>
            <div class="tf-chat-drawer" id="tf-chat-drawer" role="dialog" aria-modal="true">
                <div class="tf-chat-header">
                    <div class="tf-chat-header-title">
                        <button type="button" class="tf-chat-back-btn" onclick="closeChat()" title="กลับไปรายการ">
                            <i class="bi bi-arrow-left"></i>
                        </button>
                        <div class="tf-chat-avatar-icon" id="tf-chat-avatar">💬</div>
                        <div class="tf-chat-info">
                            <h5 id="tf-chat-title">ระบบแชท TwoFood</h5>
                            <span id="tf-chat-subtitle">เชื่อมต่อกับร้านค้าและแอดมิน</span>
                        </div>
                    </div>
                    <div style="display:flex;align-items:center;gap:6px;">
                        <button type="button" id="tf-drawer-sound-btn" class="tf-chat-sound-btn" onclick="toggleChatSound()" title="เปิด/ปิดเสียงแจ้งเตือน">🔊</button>
                        <button type="button" class="tf-chat-close-btn" onclick="closeChat()" title="ปิดหน้าต่างแชท">&times;</button>
                    </div>
                </div>
                <div class="tf-chat-closed-banner" id="tf-chat-closed-banner">
                    ⚠️ การสนทนานี้สิ้นสุดลงแล้ว เนื่องจากออเดอร์เสร็จสิ้นหรือถูกยกเลิกเกิน 24 ชั่วโมง
                </div>
                <div class="tf-chat-messages" id="tf-chat-messages">
                    <div class="tf-chat-loading">
                        <i class="bi bi-arrow-repeat spin"></i>
                        กำลังโหลดข้อความ...
                    </div>
                </div>
                <div class="tf-chat-footer" id="tf-chat-footer">
                    <form id="tf-chat-form" onsubmit="handleChatSubmit(event)">
                        <div class="tf-chat-input-wrap">
                            <textarea 
                                id="tf-chat-input" 
                                class="tf-chat-textarea" 
                                placeholder="พิมพ์ข้อความของคุณที่นี่... (สูงสุด 500 ตัวอักษร)" 
                                rows="1" 
                                maxlength="500"></textarea>
                            <button type="submit" id="tf-chat-send-btn" class="tf-chat-send-btn" title="ส่งข้อความ">
                                <i class="bi bi-send-fill"></i>
                            </button>
                        </div>
                        <div class="tf-chat-char-counter" id="tf-chat-char-counter">0 / 500</div>
                    </form>
                </div>
            </div>
        `;
        document.body.insertAdjacentHTML('beforeend', html);

        // Bind events สำหรับ textarea ขยายอัตโนมัติ และนับตัวอักษร
        const textarea = document.getElementById('tf-chat-input');
        const counter = document.getElementById('tf-chat-char-counter');
        if (textarea && counter) {
            textarea.addEventListener('input', function () {
                this.style.height = 'auto';
                this.style.height = Math.min(this.scrollHeight, 90) + 'px';
                counter.textContent = `${this.value.length} / 500`;
            });

            // กด Enter เพื่อส่ง (Shift + Enter เพื่อขึ้นบรรทัดใหม่)
            textarea.addEventListener('keydown', function (e) {
                if (e.key === 'Enter' && !e.shiftKey) {
                    e.preventDefault();
                    document.getElementById('tf-chat-form').dispatchEvent(new Event('submit', { cancelable: true }));
                }
            });
        }
    }

    function setChatSubtitle(baseText, customerPhone) {
        const subtitleEl = document.getElementById('tf-chat-subtitle');
        if (!subtitleEl) return;
        subtitleEl.textContent = baseText;
        const cleanPhone = String(customerPhone || '').trim();
        if (cleanPhone) {
            const link = document.createElement('a');
            link.className = 'tf-chat-phone-link';
            link.href = 'tel:' + cleanPhone.replace(/[^0-9+]/g, '');
            link.textContent = '📞 ' + cleanPhone;
            subtitleEl.appendChild(link);
        }
    }

    /**
     * 1. เปิดหน้าต่างแชทสำหรับออเดอร์ (Order Chat เดิม - ทำงานคงเดิม 100%)
     */
    window.openChat = function (orderId, orderTitle, customerPhone) {
        ensureChatMarkup();
        currentChatType = 'order';
        activeOrderId = parseInt(orderId, 10);
        activeCustomerId = null;

        const drawer = document.getElementById('tf-chat-drawer');
        const backdrop = document.getElementById('tf-chat-backdrop');
        const titleEl = document.getElementById('tf-chat-title');
        const bannerEl = document.getElementById('tf-chat-closed-banner');
        const inputEl = document.getElementById('tf-chat-input');
        const sendBtn = document.getElementById('tf-chat-send-btn');
        const messagesEl = document.getElementById('tf-chat-messages');

        if (titleEl) {
            titleEl.textContent = orderTitle || `แชทออเดอร์ #${orderId}`;
        }
        setChatSubtitle('สอบถามสถานะหรือแจ้งรายละเอียดออเดอร์', customerPhone);

        if (bannerEl) bannerEl.style.display = 'none';
        if (inputEl) {
            inputEl.disabled = false;
            inputEl.value = '';
            inputEl.style.height = 'auto';
            inputEl.placeholder = 'พิมพ์ข้อความของคุณที่นี่... (สูงสุด 500 ตัวอักษร)';
        }
        if (sendBtn) sendBtn.disabled = false;

        messagesEl.innerHTML = `
            <div class="tf-chat-loading">
                <i class="bi bi-arrow-repeat spin"></i>
                กำลังโหลดข้อความ...
            </div>
        `;

        drawer.classList.add('active');
        backdrop.classList.add('active');

        loadMessages(true);
        scheduleNextPolling();
    };

    /**
     * 2. เปิดหน้าต่างแชท "ติดต่อร้าน/แอดมิน" ทั่วไป (สำหรับลูกค้า)
     */
    window.openGeneralChat = function () {
        ensureChatMarkup();
        currentChatType = 'general';
        activeOrderId = null;
        activeCustomerId = null;

        const drawer = document.getElementById('tf-chat-drawer');
        const backdrop = document.getElementById('tf-chat-backdrop');
        const titleEl = document.getElementById('tf-chat-title');
        const subtitleEl = document.getElementById('tf-chat-subtitle');
        const bannerEl = document.getElementById('tf-chat-closed-banner');
        const inputEl = document.getElementById('tf-chat-input');
        const sendBtn = document.getElementById('tf-chat-send-btn');
        const messagesEl = document.getElementById('tf-chat-messages');

        if (titleEl) {
            titleEl.textContent = 'ติดต่อร้าน / แอดมิน TwoFood';
        }
        if (subtitleEl) {
            subtitleEl.textContent = 'สอบถามเรื่องทั่วไป แจ้งปัญหา หรือข้อสงสัย';
        }

        if (bannerEl) bannerEl.style.display = 'none';
        if (inputEl) {
            inputEl.disabled = false;
            inputEl.value = '';
            inputEl.style.height = 'auto';
            inputEl.placeholder = 'พิมพ์ข้อความสอบถามแอดมินได้เลย...';
        }
        if (sendBtn) sendBtn.disabled = false;

        messagesEl.innerHTML = `
            <div class="tf-chat-loading">
                <i class="bi bi-arrow-repeat spin"></i>
                กำลังโหลดข้อความ...
            </div>
        `;

        drawer.classList.add('active');
        backdrop.classList.add('active');

        loadMessages(true);
        scheduleNextPolling();
    };

    /**
     * 3. เปิดห้องแชทของลูกค้ารายใดรายหนึ่ง (สำหรับร้านค้า/แอดมินใน admin_inbox.php)
     */
    window.openAdminCustomerChat = function (customerId, customerName, customerPhone) {
        ensureChatMarkup();
        currentChatType = 'general';
        activeOrderId = null;
        activeCustomerId = parseInt(customerId, 10);

        const drawer = document.getElementById('tf-chat-drawer');
        const backdrop = document.getElementById('tf-chat-backdrop');
        const titleEl = document.getElementById('tf-chat-title');
        const bannerEl = document.getElementById('tf-chat-closed-banner');
        const inputEl = document.getElementById('tf-chat-input');
        const sendBtn = document.getElementById('tf-chat-send-btn');
        const messagesEl = document.getElementById('tf-chat-messages');

        if (titleEl) {
            titleEl.textContent = `แชทกับ: ${customerName}`;
        }
        setChatSubtitle(`ห้องติดต่อร้านค้า (ลูกค้า #${customerId})`, customerPhone);

        if (bannerEl) bannerEl.style.display = 'none';
        if (inputEl) {
            inputEl.disabled = false;
            inputEl.value = '';
            inputEl.style.height = 'auto';
            inputEl.placeholder = 'พิมพ์ข้อความตอบกลับลูกค้า...';
        }
        if (sendBtn) sendBtn.disabled = false;

        messagesEl.innerHTML = `
            <div class="tf-chat-loading">
                <i class="bi bi-arrow-repeat spin"></i>
                กำลังโหลดข้อความ...
            </div>
        `;

        drawer.classList.add('active');
        backdrop.classList.add('active');

        loadMessages(true);
        scheduleNextPolling();
    };

    /**
     * ปิดหน้าต่างแชท
     */
    window.closeChat = function () {
        const drawer = document.getElementById('tf-chat-drawer');
        const backdrop = document.getElementById('tf-chat-backdrop');

        if (drawer) drawer.classList.remove('active');
        if (backdrop) backdrop.classList.remove('active');

        activeOrderId = null;
        activeCustomerId = null;

        // สลับความเร็ว Polling กลับเป็นช่วงปิดหน้าต่างแชท
        scheduleNextPolling();

        // อัปเดตจุดแจ้งเตือนของหน้าหลักทันที
        refreshUnreadSummary();

        // หากอยู่ในหน้า admin_inbox.php ให้รีเฟรชรายการ
        if (typeof window.reloadInboxList === 'function') {
            window.reloadInboxList();
        }
    };

    /**
     * โหลดข้อความแชทจาก Server
     */
    function loadMessages(scrollToBottom) {
        let url = '';
        if (currentChatType === 'general') {
            url = 'api_chat.php?action=fetch&chat_type=general';
            if (activeCustomerId) {
                url += `&customer_id=${encodeURIComponent(activeCustomerId)}`;
            }
        } else {
            if (!activeOrderId) return;
            url = `api_chat.php?action=fetch&order_id=${encodeURIComponent(activeOrderId)}`;
        }

        fetch(url, {
            method: 'GET',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            }
        })
        .then(res => res.json())
        .then(data => {
            if (!data.success) {
                showErrorMessage(data.message || 'ไม่สามารถโหลดข้อความได้');
                return;
            }

            renderMessages(data.messages || [], data.is_closed, currentChatType === 'general');

            // หากแชทออเดอร์ถูกปิด (เกิน 24 ชม. หลังออเดอร์เสร็จ/ยกเลิก)
            const bannerEl = document.getElementById('tf-chat-closed-banner');
            const inputEl = document.getElementById('tf-chat-input');
            const sendBtn = document.getElementById('tf-chat-send-btn');

            if (data.is_closed) {
                if (bannerEl) bannerEl.style.display = 'block';
                if (inputEl) {
                    inputEl.disabled = true;
                    inputEl.placeholder = 'การสนทนานี้ปิดแล้ว ไม่สามารถส่งข้อความได้';
                }
                if (sendBtn) sendBtn.disabled = true;
            } else {
                if (bannerEl) bannerEl.style.display = 'none';
                if (inputEl) {
                    inputEl.disabled = false;
                }
                if (sendBtn) sendBtn.disabled = false;
            }

            if (scrollToBottom) {
                scrollMessagesToBottom();
            }
        })
        .catch(err => {
            console.error('Chat load error:', err);
        });
    }

    /**
     * แสดงข้อความในหน้าต่างแชท (ปลอดภัย 100% ป้องกัน XSS ด้วย textContent เท่านั้น)
     */
    function renderMessages(messages, isClosed, isGeneral) {
        const container = document.getElementById('tf-chat-messages');
        if (!container) return;

        const isNearBottom = (container.scrollHeight - container.scrollTop - container.clientHeight) < 80;

        container.innerHTML = '';

        // หากเป็นห้องติดต่อร้านทั่วไป ให้แสดงข้อความต้อนรับอัตโนมัติที่ส่วนบนสุด (ไม่ต้องบันทึก DB)
        if (isGeneral) {
            const welcomeCard = document.createElement('div');
            welcomeCard.className = 'tf-chat-welcome-notice';
            welcomeCard.style.cssText = 'background: #FAF5FF; border: 1.5px dashed #C4B5FD; border-radius: 14px; padding: 12px 14px; text-align: center; color: #5B21B6; font-size: 0.82rem; line-height: 1.45; font-weight: 600; margin-bottom: 8px;';
            welcomeCard.innerHTML = '<span style="font-size:1.1rem;display:block;margin-bottom:2px;">👋 TwoFood ยินดีต้อนรับ</span>';
            const welcomeMsg = document.createElement('div');
            welcomeMsg.textContent = 'สอบถามเรื่องทั่วไปได้เลย หากถามเรื่องออเดอร์ให้กดแชทที่การ์ดออเดอร์';
            welcomeCard.appendChild(welcomeMsg);
            container.appendChild(welcomeCard);
        }

        if (messages.length === 0) {
            const emptyEl = document.createElement('div');
            emptyEl.className = 'tf-chat-empty';
            emptyEl.innerHTML = '<i class="bi bi-chat-heart"></i>';
            const emptyText = document.createElement('div');
            emptyText.textContent = isClosed 
                ? 'ไม่มีประวัติข้อความในออเดอร์นี้' 
                : 'ยังไม่มีข้อความ เริ่มต้นส่งข้อความเพื่อพูดคุยได้เลยครับ';
            emptyEl.appendChild(emptyText);
            container.appendChild(emptyEl);
            return;
        }

        let lastDate = '';

        messages.forEach(msg => {
            if (msg.date_formatted && msg.date_formatted !== lastDate) {
                lastDate = msg.date_formatted;
                const divider = document.createElement('div');
                divider.className = 'tf-chat-date-divider';
                const dateSpan = document.createElement('span');
                dateSpan.textContent = msg.date_formatted;
                divider.appendChild(dateSpan);
                container.appendChild(divider);
            }

            const row = document.createElement('div');
            row.className = `tf-msg-row ${msg.is_self ? 'self' : 'other'}`;

            if (!msg.is_self) {
                const senderEl = document.createElement('div');
                senderEl.className = 'tf-msg-sender';

                const nameSpan = document.createElement('span');
                nameSpan.textContent = msg.sender_name || 'ผู้สนทนา';
                senderEl.appendChild(nameSpan);

                const roleBadge = document.createElement('span');
                roleBadge.className = `role-tag ${msg.sender_role || 'customer'}`;
                if (msg.sender_role === 'kitchen') {
                    roleBadge.textContent = 'ห้องครัว';
                } else if (msg.sender_role === 'admin') {
                    roleBadge.textContent = 'แอดมิน';
                } else {
                    roleBadge.textContent = 'ลูกค้า';
                }
                senderEl.appendChild(roleBadge);
                row.appendChild(senderEl);
            }

            // 🛡️ กล่องข้อความปลอดภัย ป้องกัน XSS ด้วย textContent เท่านั้น
            const bubble = document.createElement('div');
            bubble.className = 'tf-msg-bubble';
            bubble.textContent = msg.message;
            row.appendChild(bubble);

            // รายละเอียดเวลาและสถานะอ่าน
            const meta = document.createElement('div');
            meta.className = 'tf-msg-meta';

            const timeSpan = document.createElement('span');
            timeSpan.textContent = msg.time_formatted || '';
            meta.appendChild(timeSpan);

            if (msg.is_self) {
                const readSpan = document.createElement('span');
                readSpan.className = 'tf-read-receipt';
                if (msg.is_read) {
                    readSpan.textContent = ' • อ่านแล้ว';
                } else {
                    readSpan.textContent = ' • ส่งแล้ว';
                    readSpan.style.color = '#94a3b8';
                }
                meta.appendChild(readSpan);
            }

            row.appendChild(meta);
            container.appendChild(row);
        });

        if (isNearBottom) {
            scrollMessagesToBottom();
        }
    }

    function scrollMessagesToBottom() {
        const container = document.getElementById('tf-chat-messages');
        if (container) {
            container.scrollTop = container.scrollHeight;
        }
    }

    function showErrorMessage(msg) {
        const container = document.getElementById('tf-chat-messages');
        if (!container) return;
        container.innerHTML = '';
        const errEl = document.createElement('div');
        errEl.className = 'tf-chat-empty text-danger';
        errEl.innerHTML = '<i class="bi bi-exclamation-triangle-fill"></i>';
        const text = document.createElement('div');
        text.textContent = msg;
        errEl.appendChild(text);
        container.appendChild(errEl);
    }

    /**
     * ส่งข้อความแชท
     */
    window.handleChatSubmit = function (e) {
        if (e && e.preventDefault) e.preventDefault();
        if (isSending) return;

        // ถ้าเป็นแชทออเดอร์แต่ไม่มี activeOrderId ให้ปฏิเสธ
        if (currentChatType === 'order' && !activeOrderId) return;

        const input = document.getElementById('tf-chat-input');
        const sendBtn = document.getElementById('tf-chat-send-btn');
        const text = input ? input.value.trim() : '';

        if (!text) {
            return;
        }

        if (text.length > 500) {
            alert('ข้อความต้องไม่เกิน 500 ตัวอักษร');
            return;
        }

        const csrfToken = getCsrfToken();
        if (!csrfToken) {
            alert('ไม่พบ CSRF Token กรุณารีเฟรชหน้าเว็บ');
            return;
        }

        isSending = true;
        if (sendBtn) sendBtn.disabled = true;

        const formData = new FormData();
        formData.append('action', 'send');
        formData.append('chat_type', currentChatType);
        formData.append('message', text);
        formData.append('csrf_token', csrfToken);

        if (currentChatType === 'order') {
            formData.append('order_id', activeOrderId);
        } else if (activeCustomerId) {
            formData.append('customer_id', activeCustomerId);
        }

        fetch('api_chat.php', {
            method: 'POST',
            headers: {
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: formData
        })
        .then(async res => {
            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.success) {
                throw new Error(data.message || 'ส่งข้อความไม่สำเร็จ');
            }
            return data;
        })
        .then(data => {
            if (input) {
                input.value = '';
                input.style.height = 'auto';
                const counter = document.getElementById('tf-chat-char-counter');
                if (counter) counter.textContent = '0 / 500';
            }
            loadMessages(true);

            // หากอยู่ในหน้า admin_inbox.php ให้รีเฟรชรายการ
            if (typeof window.reloadInboxList === 'function') {
                window.reloadInboxList();
            }
        })
        .catch(err => {
            alert(err.message || 'เกิดข้อผิดพลาดในการส่งข้อความ');
        })
        .finally(() => {
            isSending = false;
            if (sendBtn) sendBtn.disabled = false;
            if (input) input.focus();
        });
    };

    // =============================================================
    // ระบบเสียงแจ้งเตือนแชท (Web Audio API - ปลอดภัย 100% ไม่โหลดภายนอก)
    // =============================================================
    let tfAudioCtx = null;
    let tfAudioUnlocked = false;

    function getAudioContext() {
        if (!tfAudioUnlocked) return null;
        if (!tfAudioCtx) {
            const AudioContextClass = window.AudioContext || window.webkitAudioContext;
            if (AudioContextClass) {
                tfAudioCtx = new AudioContextClass();
            }
        }
        return tfAudioCtx;
    }

    // ปลดล็อค Autoplay เมื่อผู้ใช้คลิกหรือแตะบนหน้าจอครั้งแรก
    function unlockAudioContext() {
        tfAudioUnlocked = true;
        const ctx = getAudioContext();
        if (ctx && ctx.state === 'suspended') {
            ctx.resume().catch(() => {});
        }
    }
    ['click', 'touchstart', 'keydown'].forEach(evt => {
        document.addEventListener(evt, unlockAudioContext, { once: true, passive: true });
    });

    // ตรวจสอบและจัดการสถานะเปิด/ปิดเสียง (ค่าเริ่มต้น = เปิด)
    function isSoundEnabled() {
        return localStorage.getItem('tf_chat_sound_enabled') !== 'false';
    }

    window.toggleChatSound = function () {
        const current = isSoundEnabled();
        const nextState = !current;
        localStorage.setItem('tf_chat_sound_enabled', nextState ? 'true' : 'false');
        updateAllSoundButtons();
        if (nextState) {
            playChatSoundTone();
        }
    };

    function updateAllSoundButtons() {
        const enabled = isSoundEnabled();
        const icon = enabled ? '🔊' : '🔇';
        const label = enabled ? 'เสียงเปิด' : 'เสียงปิด';

        // 1. ปุ่มในหัวหน้าต่างแชท (Chat Drawer Header)
        const drawerBtn = document.getElementById('tf-drawer-sound-btn');
        if (drawerBtn) {
            drawerBtn.textContent = icon;
            drawerBtn.title = enabled ? 'ปิดเสียงแจ้งเตือนแชท' : 'เปิดเสียงแจ้งเตือนแชท';
            if (enabled) drawerBtn.classList.remove('muted');
            else drawerBtn.classList.add('muted');
        }

        // 2. ปุ่มใน Header ของเว็บไซต์
        document.querySelectorAll('.tf-sound-toggle-btn').forEach(btn => {
            btn.innerHTML = `<span>${icon}</span> <span>${label}</span>`;
            btn.title = enabled ? 'ปิดเสียงแจ้งเตือนแชท' : 'เปิดเสียงแจ้งเตือนแชท';
            if (enabled) btn.classList.remove('muted');
            else btn.classList.add('muted');
        });
    }

    function playChatSoundTone() {
        if (!isSoundEnabled()) return;
        try {
            const ctx = getAudioContext();
            if (!ctx) return;
            if (ctx.state === 'suspended') {
                ctx.resume().catch(() => {});
            }

            const now = ctx.currentTime;
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();

            osc.type = 'sine';

            // แยกโทนเสียง: ร้านค้า (เสียงใสชัดเจน E5->B5) / ลูกค้า (เสียงนุ่มนวลอบอุ่น G5->C6)
            const isShop = window.location.pathname.includes('admin_') || 
                           document.body.classList.contains('admin-role') || 
                           window.TF_IS_ADMIN;

            if (isShop) {
                osc.frequency.setValueAtTime(659.25, now);
                osc.frequency.exponentialRampToValueAtTime(987.77, now + 0.12);
            } else {
                osc.frequency.setValueAtTime(783.99, now);
                osc.frequency.exponentialRampToValueAtTime(1046.50, now + 0.15);
            }

            gain.gain.setValueAtTime(0.18, now);
            gain.gain.exponentialRampToValueAtTime(0.001, now + 0.45);

            osc.connect(gain);
            gain.connect(ctx.destination);

            osc.start(now);
            osc.stop(now + 0.45);
        } catch (e) {
            // ดักจับ error เงียบๆ ป้องกันหน้าพังเมื่อติดข้อจำกัด Autoplay
        }
    }

    // =============================================================
    // ระบบแจ้งเตือน TOAST มุมจอ (ความปลอดภัยสูง: ใช้ textContent เท่านั้น)
    // =============================================================
    let lastNotifiedMsgId = parseInt(localStorage.getItem('tf_chat_last_notified_id') || '0', 10);

    function showChatToastNotification(msgData) {
        if (!msgData || !msgData.id) return;

        let container = document.getElementById('tf-toast-container');
        if (!container) {
            container = document.createElement('div');
            container.id = 'tf-toast-container';
            container.className = 'tf-toast-container';
            document.body.appendChild(container);
        }

        const toast = document.createElement('div');
        toast.className = 'tf-chat-toast';
        toast.setAttribute('role', 'alert');

        const iconWrap = document.createElement('div');
        iconWrap.className = 'tf-toast-icon';
        iconWrap.textContent = msgData.chat_type === 'order' ? '📦' : '💬';

        const contentWrap = document.createElement('div');
        contentWrap.className = 'tf-toast-content';

        const titleEl = document.createElement('div');
        titleEl.className = 'tf-toast-title';
        const sender = msgData.sender_name || 'มีข้อความใหม่';
        titleEl.textContent = msgData.chat_type === 'order' 
            ? `${sender} (ออเดอร์ #${msgData.order_id})` 
            : `${sender} (ติดต่อร้าน)`;

        const bodyEl = document.createElement('div');
        bodyEl.className = 'tf-toast-body';
        // 🛡️ ปลอดภัย 100% ป้องกัน XSS ด้วย textContent ห้ามใช้ innerHTML กับข้อความผู้ใช้
        bodyEl.textContent = msgData.message || '';

        contentWrap.appendChild(titleEl);
        contentWrap.appendChild(bodyEl);

        const closeBtn = document.createElement('button');
        closeBtn.className = 'tf-toast-close';
        closeBtn.type = 'button';
        closeBtn.textContent = '×';
        closeBtn.onclick = function (e) {
            e.stopPropagation();
            toast.remove();
        };

        toast.appendChild(iconWrap);
        toast.appendChild(contentWrap);
        toast.appendChild(closeBtn);

        // เมื่อคลิก Toast จะเปิดห้องแชทนั้นทันที
        toast.onclick = function () {
            toast.remove();
            if (msgData.chat_type === 'general') {
                const isShop = window.location.pathname.includes('admin_') || window.TF_IS_ADMIN;
                if (isShop && msgData.customer_id) {
                    if (typeof openAdminCustomerChat === 'function') {
                        openAdminCustomerChat(msgData.customer_id, msgData.sender_name);
                    } else {
                        window.location.href = `admin_inbox.php?open=${encodeURIComponent(msgData.customer_id)}`;
                    }
                } else {
                    openGeneralChat();
                }
            } else if (msgData.order_id) {
                openChat(msgData.order_id, `ออเดอร์ #${msgData.order_id}`);
            }
        };

        container.appendChild(toast);

        // ปิด Toast อัตโนมัติใน 6 วินาที
        setTimeout(() => {
            if (toast.parentNode) {
                toast.style.animation = 'tfToastFadeOut 0.4s ease forwards';
                setTimeout(() => { if (toast.parentNode) toast.remove(); }, 400);
            }
        }, 6000);
    }

    // =============================================================
    // ระบบอัปเดต Document Title "(N) TwoFood"
    // =============================================================
    let basePageTitle = document.title;
    function updateBrowserTabTitle(unreadTotal) {
        const cleanBase = basePageTitle.replace(/^\(\d+\+?\)\s*/, '');
        if (unreadTotal > 0) {
            const countStr = unreadTotal > 99 ? '99+' : unreadTotal;
            document.title = `(${countStr}) ${cleanBase}`;
        } else {
            document.title = cleanBase;
        }
    }

    // =============================================================
    // ระบบ POLLING อัจฉริยะ (15s ปิด, 8s เปิด, 30s แท็บซ่อน)
    // =============================================================
    let dynamicPollTimer = null;

    function getPollIntervalMs() {
        if (document.hidden) {
            return 30000; // แท็บไม่ได้มองเห็น: ปรับเป็น 30 วินาที
        }
        const isDrawerOpen = document.getElementById('tf-chat-drawer')?.classList.contains('active');
        return isDrawerOpen ? 4000 : 5000; // เปิดแชท = 4 วินาที, ปิด = 5 วินาที
    }

    let chatPollingStopped = false;

    function isUserLoggedIn() {
        const meta = document.querySelector('meta[name="tf-logged-in"]');
        if (meta && meta.getAttribute('content') === '0') {
            return false;
        }
        if (window.TF_LOGGED_IN === false) {
            return false;
        }
        return true;
    }

    function scheduleNextPolling() {
        if (dynamicPollTimer) clearTimeout(dynamicPollTimer);
        if (chatPollingStopped || !isUserLoggedIn()) return;
        const interval = getPollIntervalMs();
        dynamicPollTimer = setTimeout(async () => {
            await executeDynamicChatPoll();
            scheduleNextPolling();
        }, interval);
    }

    async function executeDynamicChatPoll() {
        if (chatPollingStopped || !isUserLoggedIn()) return;

        const drawer = document.getElementById('tf-chat-drawer');
        const isDrawerOpen = drawer && drawer.classList.contains('active');

        // หากเปิดหน้าต่างแชทอยู่ ให้ดึงข้อความใหม่ในห้องที่กำลังเปิด
        if (isDrawerOpen) {
            loadMessages(false);
        }

        // ดึงข้อมูล Unread Summary
        try {
            const res = await fetch('api_chat.php?action=unread_summary', {
                method: 'GET',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                }
            });
            if (res.status === 401 || res.status === 403) {
                chatPollingStopped = true;
                if (dynamicPollTimer) clearTimeout(dynamicPollTimer);
                return;
            }
            if (!res.ok) return;
            const data = await res.json();
            if (!data.success) return;

            // 1. จุดแจ้งเตือนบนการ์ดออเดอร์
            if (data.unread) {
                document.querySelectorAll('.chat-unread-dot[data-order-id]').forEach(badge => {
                    const oid = badge.getAttribute('data-order-id');
                    const count = parseInt(data.unread[oid] || 0, 10);
                    if (count > 0) {
                        badge.textContent = count > 99 ? '99+' : count;
                        badge.style.display = 'inline-flex';
                    } else {
                        badge.style.display = 'none';
                        badge.textContent = '';
                    }
                });
            }

            // 2. จุดแจ้งเตือนห้องติดต่อแอดมิน (ฝั่งลูกค้า) และปุ่มกล่องข้อความ (ฝั่งแม่ค้า/แอดมิน)
            const genCount = parseInt(data.general_unread || 0, 10);
            const totalUnread = parseInt(data.total_unread !== undefined ? data.total_unread : (genCount + Object.values(data.unread || {}).reduce((a, b) => a + b, 0)), 10);

            document.querySelectorAll('.general-chat-unread-badge').forEach(b => {
                if (genCount > 0) {
                    b.textContent = genCount > 99 ? '99+' : genCount;
                    b.style.display = 'inline-flex';
                } else {
                    b.style.display = 'none';
                    b.textContent = '';
                }
            });

            document.querySelectorAll('#admin-inbox-badge, .admin-inbox-badge').forEach(b => {
                if (totalUnread > 0) {
                    b.textContent = totalUnread > 99 ? '99+' : totalUnread;
                    b.style.display = 'inline-flex';
                } else {
                    b.style.display = 'none';
                    b.textContent = '';
                }
            });

            // 3. อัปเดต Document Title "(N) TwoFood"
            updateBrowserTabTitle(totalUnread);

            // 4. ตรวจสอบข้อความใหม่เพื่อแสดง Toast และเล่นเสียง
            if (data.latest_message && data.latest_message.id) {
                const latest = data.latest_message;
                if (latest.id > lastNotifiedMsgId) {
                    lastNotifiedMsgId = latest.id;
                    localStorage.setItem('tf_chat_last_notified_id', latest.id);

                    // ตรวจสอบว่ากำลังเปิดหน้าต่างแชทของห้องนี้อยู่หรือไม่
                    let isRoomCurrentlyOpen = false;
                    if (isDrawerOpen) {
                        if (latest.chat_type === 'order' && activeOrderId === latest.order_id) {
                            isRoomCurrentlyOpen = true;
                        } else if (latest.chat_type === 'general') {
                            if (activeCustomerId && activeCustomerId === latest.customer_id) {
                                isRoomCurrentlyOpen = true;
                            } else if (!activeOrderId && !activeCustomerId) {
                                isRoomCurrentlyOpen = true; // ลูกค้าเปิดห้องทั่วไปของตนเองอยู่
                            }
                        }
                    }

                    // ถ้าห้องนั้นไม่ได้เปิดอยู่หน้าจอ ให้แสดง Toast และเล่นเสียงแจ้งเตือน!
                    if (!isRoomCurrentlyOpen) {
                        playChatSoundTone();
                        showChatToastNotification(latest);
                    }
                }
            }
        } catch (err) {
            // ป้องกันข้อผิดพลาดเงียบใน background polling
        }
    }

    // ฟังก์ชันช่วยรีเฟรชสรุปข้อความ (รักษาการทำงานเดิม)
    window.refreshUnreadSummary = function () {
        executeDynamicChatPoll();
    };

    // ตรวจจับการสลับแท็บเพื่อปรับช่วงเวลา Polling ทันที
    document.addEventListener('visibilitychange', () => {
        scheduleNextPolling();
        if (!document.hidden) {
            executeDynamicChatPoll();
        }
    });

    // เริ่มต้นทำงานเมื่อเอกสารโหลดเสร็จ
    document.addEventListener('DOMContentLoaded', function () {
        ensureChatMarkup();
        updateAllSoundButtons();
        executeDynamicChatPoll();
        scheduleNextPolling();
    });

})();
