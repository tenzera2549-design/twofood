/**
 * slip-viewer.js - หน้าต่างแสดงสลิปการโอนเงิน (TwoFood Payment Slip Viewer)
 * รองรับ Fit-to-Screen, ซูมเข้า/ออก, คลิก/แตะเพื่อขยาย, ลากเลื่อนดูเมื่อซูม, และคืนค่าขนาดเดิม
 */
(function () {
    'use strict';

    const MIN_SCALE = 1;
    const MAX_SCALE = 4;
    const STEP_SCALE = 0.5;

    let currentScale = 1;
    let panX = 0;
    let panY = 0;
    let isDragging = false;
    let didMove = false;
    let startX = 0;
    let startY = 0;
    let startPanX = 0;
    let startPanY = 0;

    function injectStyles() {
        if (document.getElementById('tf-slip-viewer-styles')) return;
        const style = document.createElement('style');
        style.id = 'tf-slip-viewer-styles';
        style.textContent = `
            .tf-sv-overlay {
                position: fixed; inset: 0; z-index: 100050;
                background: rgba(15, 23, 42, 0.78);
                backdrop-filter: blur(6px);
                -webkit-backdrop-filter: blur(6px);
                display: none; align-items: center; justify-content: center;
                padding: 12px; font-family: 'Prompt', sans-serif;
            }
            .tf-sv-overlay.is-open { display: flex; }
            .tf-sv-dialog {
                width: min(94vw, 680px);
                max-height: 92vh;
                background: #ffffff;
                border-radius: 22px;
                box-shadow: 0 24px 60px rgba(0, 0, 0, 0.42);
                border: 1.5px solid #ede9fe;
                display: flex; flex-direction: column;
                overflow: hidden;
            }
            .tf-sv-header {
                background: linear-gradient(135deg, #6d28d9 0%, #7c3aed 100%);
                color: #ffffff;
                padding: 12px 16px;
                display: flex; align-items: center; justify-content: space-between; gap: 10px;
                flex-shrink: 0;
            }
            .tf-sv-title {
                font-size: 0.98rem; font-weight: 800; margin: 0;
                display: flex; align-items: center; gap: 8px;
                min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
            }
            .tf-sv-close {
                width: 34px; height: 34px; border-radius: 50%;
                border: none; background: rgba(255, 255, 255, 0.2);
                color: #ffffff; font-size: 1.2rem; font-weight: 700;
                display: inline-flex; align-items: center; justify-content: center;
                cursor: pointer; flex-shrink: 0; transition: background 0.15s;
            }
            .tf-sv-close:hover { background: rgba(255, 255, 255, 0.34); }
            .tf-sv-stage-wrap {
                background: #f8fafc;
                padding: 12px;
                flex: 1; min-height: 0;
                display: flex; align-items: center; justify-content: center;
            }
            .tf-sv-frame {
                width: 100%;
                height: min(65vh, 560px);
                background: #ffffff;
                border-radius: 16px;
                border: 1.5px solid #e2e8f0;
                box-shadow: inset 0 1px 4px rgba(15, 23, 42, 0.05);
                position: relative;
                overflow: hidden;
                display: flex; align-items: center; justify-content: center;
                user-select: none;
                -webkit-user-select: none;
                touch-action: none;
            }
            .tf-sv-img {
                max-width: 100%;
                max-height: 100%;
                width: auto;
                height: auto;
                object-fit: contain;
                transform-origin: center center;
                transition: transform 0.14s ease-out;
                cursor: zoom-in;
                will-change: transform;
                display: block;
            }
            .tf-sv-img.is-zoomed { cursor: grab; }
            .tf-sv-img.is-dragging { cursor: grabbing; transition: none; }
            .tf-sv-state {
                position: absolute; inset: 0;
                display: flex; flex-direction: column; align-items: center; justify-content: center;
                text-align: center; padding: 20px; color: #64748b; background: #ffffff;
            }
            .tf-sv-toolbar {
                background: #ffffff;
                border-top: 1px solid #ede9fe;
                padding: 10px 14px;
                display: flex; align-items: center; justify-content: center; gap: 8px; flex-wrap: wrap;
                flex-shrink: 0;
            }
            .tf-sv-btn {
                border: 1.5px solid #ddd6fe;
                background: #f5f3ff;
                color: #5b21b6;
                border-radius: 999px;
                padding: 6px 13px;
                font-size: 0.82rem; font-weight: 700;
                display: inline-flex; align-items: center; gap: 5px;
                cursor: pointer; transition: all 0.15s;
            }
            .tf-sv-btn:hover:not(:disabled) { background: #ede9fe; border-color: #c4b5fd; }
            .tf-sv-btn:disabled { opacity: 0.45; cursor: not-allowed; }
            .tf-sv-btn.is-primary {
                background: linear-gradient(135deg, #7c3aed, #6d28d9);
                border-color: transparent; color: #ffffff;
            }
            .tf-sv-zoom-badge {
                min-width: 56px; text-align: center;
                font-size: 0.82rem; font-weight: 800; color: #4c1d95;
                font-variant-numeric: tabular-nums;
            }
            .tf-sv-hint {
                font-size: 0.72rem; color: #64748b; width: 100%; text-align: center; margin-top: 2px;
            }
        `;
        document.head.appendChild(style);
    }

    function ensureMarkup() {
        injectStyles();
        if (document.getElementById('tfSlipViewerOverlay')) return;

        const overlay = document.createElement('div');
        overlay.id = 'tfSlipViewerOverlay';
        overlay.className = 'tf-sv-overlay';
        overlay.setAttribute('role', 'dialog');
        overlay.setAttribute('aria-modal', 'true');
        overlay.innerHTML = `
            <div class="tf-sv-dialog">
                <div class="tf-sv-header">
                    <h5 class="tf-sv-title" id="tfSvTitle"><i class="bi bi-receipt"></i> <span>สลิปโอนเงิน</span></h5>
                    <button type="button" class="tf-sv-close" id="tfSvCloseBtn" aria-label="ปิด">&times;</button>
                </div>
                <div class="tf-sv-stage-wrap">
                    <div class="tf-sv-frame" id="tfSvFrame">
                        <div class="tf-sv-state" id="tfSvLoading" style="display:none;">
                            <div class="spinner-border mb-2" style="color:#7c3aed;" role="status"></div>
                            <div class="small fw-semibold">กำลังโหลดรูปสลิป...</div>
                        </div>
                        <div class="tf-sv-state" id="tfSvError" style="display:none;">
                            <i class="bi bi-file-earmark-x fs-1 mb-2 text-secondary"></i>
                            <div class="fw-bold text-dark">ไม่พบไฟล์สลิปการโอนเงิน</div>
                            <div class="small">ไฟล์สลิปอาจถูกลบหรือไม่พร้อมใช้งาน</div>
                        </div>
                        <img id="tfSvImg" class="tf-sv-img" src="" alt="สลิปโอนเงิน" draggable="false">
                    </div>
                </div>
                <div class="tf-sv-toolbar">
                    <button type="button" class="tf-sv-btn" id="tfSvZoomOutBtn" title="ซูมออก"><i class="bi bi-zoom-out"></i> ซูมออก</button>
                    <span class="tf-sv-zoom-badge" id="tfSvZoomLabel">100%</span>
                    <button type="button" class="tf-sv-btn" id="tfSvZoomInBtn" title="ซูมเข้า"><i class="bi bi-zoom-in"></i> ซูมเข้า</button>
                    <button type="button" class="tf-sv-btn is-primary" id="tfSvResetBtn" title="คืนค่าขนาดเดิม"><i class="bi bi-arrow-counterclockwise"></i> ขนาดเดิม</button>
                    <div class="tf-sv-hint">คลิก/แตะที่รูปเพื่อขยาย · ลากเพื่อเลื่อนดูเมื่อซูม</div>
                </div>
            </div>
        `;
        document.body.appendChild(overlay);

        const img     = document.getElementById('tfSvImg');
        const frame   = document.getElementById('tfSvFrame');
        const closeBt = document.getElementById('tfSvCloseBtn');

        closeBt.addEventListener('click', closeSlipViewer);
        overlay.addEventListener('click', (e) => {
            if (e.target === overlay) closeSlipViewer();
        });
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && overlay.classList.contains('is-open')) {
                closeSlipViewer();
            }
        });

        document.getElementById('tfSvZoomInBtn').addEventListener('click', () => setZoom(currentScale + STEP_SCALE));
        document.getElementById('tfSvZoomOutBtn').addEventListener('click', () => setZoom(currentScale - STEP_SCALE));
        document.getElementById('tfSvResetBtn').addEventListener('click', resetTransform);

        frame.addEventListener('wheel', (e) => {
            e.preventDefault();
            const delta = e.deltaY < 0 ? 0.25 : -0.25;
            setZoom(currentScale + delta);
        }, { passive: false });

        img.addEventListener('pointerdown', (e) => {
            isDragging = true;
            didMove = false;
            startX = e.clientX;
            startY = e.clientY;
            startPanX = panX;
            startPanY = panY;
            if (currentScale > 1) {
                img.classList.add('is-dragging');
            }
            try { img.setPointerCapture(e.pointerId); } catch (err) {}
        });

        img.addEventListener('pointermove', (e) => {
            if (!isDragging) return;
            const dx = e.clientX - startX;
            const dy = e.clientY - startY;
            if (Math.abs(dx) > 4 || Math.abs(dy) > 4) {
                didMove = true;
            }
            if (currentScale > 1) {
                panX = startPanX + dx;
                panY = startPanY + dy;
                clampPan();
                applyTransform();
            }
        });

        function endPointer(e) {
            if (!isDragging) return;
            isDragging = false;
            img.classList.remove('is-dragging');
            try { img.releasePointerCapture(e.pointerId); } catch (err) {}
            if (!didMove) {
                setZoom(currentScale > 1 ? 1 : 2);
            }
        }
        img.addEventListener('pointerup', endPointer);
        img.addEventListener('pointercancel', endPointer);
    }

    function clampPan() {
        const frame = document.getElementById('tfSvFrame');
        const img   = document.getElementById('tfSvImg');
        if (!frame || !img) return;
        const maxX = Math.max(0, (img.clientWidth * currentScale - frame.clientWidth) / 2 + 40);
        const maxY = Math.max(0, (img.clientHeight * currentScale - frame.clientHeight) / 2 + 40);
        panX = Math.max(-maxX, Math.min(maxX, panX));
        panY = Math.max(-maxY, Math.min(maxY, panY));
    }

    function applyTransform() {
        const img = document.getElementById('tfSvImg');
        const label = document.getElementById('tfSvZoomLabel');
        const outBtn = document.getElementById('tfSvZoomOutBtn');
        const inBtn = document.getElementById('tfSvZoomInBtn');
        if (!img) return;

        img.style.transform = `translate3d(${panX}px, ${panY}px, 0) scale(${currentScale})`;
        img.classList.toggle('is-zoomed', currentScale > 1);
        if (label) label.textContent = Math.round(currentScale * 100) + '%';
        if (outBtn) outBtn.disabled = currentScale <= MIN_SCALE;
        if (inBtn) inBtn.disabled = currentScale >= MAX_SCALE;
    }

    function setZoom(nextScale) {
        currentScale = Math.max(MIN_SCALE, Math.min(MAX_SCALE, Math.round(nextScale * 100) / 100));
        if (currentScale <= 1) {
            panX = 0;
            panY = 0;
        } else {
            clampPan();
        }
        applyTransform();
    }

    function resetTransform() {
        currentScale = 1;
        panX = 0;
        panY = 0;
        applyTransform();
    }

    function closeSlipViewer() {
        const overlay = document.getElementById('tfSlipViewerOverlay');
        if (!overlay) return;
        if (document.activeElement && overlay.contains(document.activeElement)) {
            document.activeElement.blur();
        }
        overlay.classList.remove('is-open');
    }

    window.openTwoFoodSlipViewer = function (imgSrc, orderId, customerName) {
        ensureMarkup();
        resetTransform();

        const overlay = document.getElementById('tfSlipViewerOverlay');
        const titleEl = document.getElementById('tfSvTitle');
        const imgEl   = document.getElementById('tfSvImg');
        const loadEl  = document.getElementById('tfSvLoading');
        const errEl   = document.getElementById('tfSvError');

        const oidStr = orderId ? (' (ออเดอร์ #' + orderId + ')') : '';
        const nameStr = customerName ? (' · คุณ' + customerName) : '';
        const span = titleEl ? titleEl.querySelector('span') : null;
        if (span) span.textContent = 'สลิปโอนเงิน' + oidStr + nameStr;

        if (loadEl) loadEl.style.display = 'flex';
        if (errEl) errEl.style.display = 'none';
        if (imgEl) {
            imgEl.style.display = 'none';
            imgEl.onload = function () {
                if (loadEl) loadEl.style.display = 'none';
                imgEl.style.display = 'block';
                resetTransform();
            };
            imgEl.onerror = function () {
                if (loadEl) loadEl.style.display = 'none';
                if (errEl) errEl.style.display = 'flex';
                imgEl.style.display = 'none';
            };
            imgEl.src = imgSrc;
        }

        overlay.classList.add('is-open');
    };
})();
