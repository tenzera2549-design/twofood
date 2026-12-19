/**
 * TwoFood Customer Theme & Color Customizer
 * Allows buyers to choose preset palettes or pick any custom primary color.
 * Persists selected color in localStorage across all storefront pages.
 */

(function () {
    // Preset Palettes
    const presets = [
        { name: 'Crimson', color: '#ff385c', icon: '🍓' },
        { name: 'Sunset', color: '#ff6b6b', icon: '🍊' },
        { name: 'Matcha', color: '#10b981', icon: '🍵' },
        { name: 'Ocean', color: '#3b82f6', icon: '🌊' },
        { name: 'Purple', color: '#8b5cf6', icon: '🍇' },
        { name: 'Midnight', color: '#1e293b', icon: '🖤' }
    ];

    // Function to set primary theme color
    function applyThemeColor(color) {
        if (!color) return;
        document.documentElement.style.setProperty('--primary', color);
        document.documentElement.style.setProperty('--primary-hover', adjustColorBrightness(color, -20));
        document.documentElement.style.setProperty('--primary-dark', adjustColorBrightness(color, -40));
        document.documentElement.style.setProperty('--shadow-glow', `0 8px 25px ${hexToRgba(color, 0.35)}`);

        // Save preference
        localStorage.setItem('twofood_theme_color', color);

        // Update active swatch state
        document.querySelectorAll('.theme-swatch').forEach(swatch => {
            if (swatch.getAttribute('data-color') === color) {
                swatch.classList.add('active');
            } else {
                swatch.classList.remove('active');
            }
        });

        // Update color picker value
        const colorPicker = document.getElementById('customColorPickerInput');
        if (colorPicker) {
            colorPicker.value = color;
        }
    }

    // Helper: Adjust color brightness
    function adjustColorBrightness(hex, percent) {
        let num = parseInt(hex.replace('#', ''), 16),
            amt = Math.round(2.55 * percent),
            R = (num >> 16) + amt,
            G = (num >> 8 & 0x00FF) + amt,
            B = (num & 0x0000FF) + amt;

        return '#' + (0x1000000 + (R < 255 ? R < 1 ? 0 : R : 255) * 0x10000 +
            (G < 255 ? G < 1 ? 0 : G : 255) * 0x100 +
            (B < 255 ? B < 1 ? 0 : B : 255))
            .toString(16).slice(1);
    }

    // Helper: Hex to RGBA
    function hexToRgba(hex, alpha) {
        let c = hex.replace('#', '');
        if (c.length === 3) c = c.split('').map(x => x + x).join('');
        let num = parseInt(c, 16);
        return `rgba(${(num >> 16) & 255}, ${(num >> 8) & 255}, ${num & 255}, ${alpha})`;
    }

    // Load saved color on startup
    const savedColor = localStorage.getItem('twofood_theme_color') || '#ff385c';
    applyThemeColor(savedColor);

    // Inject Floating Button and Offcanvas Drawer into DOM when ready
    document.addEventListener('DOMContentLoaded', () => {
        // Build Floating Action Button
        const floatBtn = document.createElement('button');
        floatBtn.className = 'theme-customizer-btn';
        floatBtn.innerHTML = '<i class="bi bi-palette-fill"></i>';
        floatBtn.title = 'ปรับแต่งโทนสีเว็บ';
        floatBtn.setAttribute('data-bs-toggle', 'offcanvas');
        floatBtn.setAttribute('data-bs-target', '#themeCustomizerOffcanvas');

        // Build Offcanvas Drawer HTML
        const offcanvas = document.createElement('div');
        offcanvas.className = 'offcanvas offcanvas-end rounded-start-4 border-0 shadow-lg';
        offcanvas.id = 'themeCustomizerOffcanvas';
        offcanvas.tabIndex = -1;

        let presetSwatchesHTML = presets.map(p => `
            <button type="button" class="theme-swatch ${savedColor === p.color ? 'active' : ''}" 
                    data-color="${p.color}" style="background-color: ${p.color};"
                    onclick="window.applyTwoFoodTheme('${p.color}')" title="${p.name}">
                <span class="swatch-icon">${p.icon}</span>
            </button>
        `).join('');

        offcanvas.innerHTML = `
            <div class="offcanvas-header bg-light border-bottom py-3">
                <h5 class="offcanvas-title fw-bold text-dark d-flex align-items-center gap-2">
                    <i class="bi bi-palette2 text-danger fs-4"></i> ปรับแต่งโทนสีเว็บไซต์
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="offcanvas"></button>
            </div>
            <div class="offcanvas-body p-4">
                <p class="text-muted small mb-4">
                    คุณสามารถเลือกธีมสีสำเร็จรูป หรือหมุนวงล้อเลือกสีที่คุณชอบได้ตามใจต้องการ ระบบจะจำสีที่คุณเลือกไว้อัตโนมัติทุกหน้า!
                </p>

                <h6 class="fw-bold text-dark mb-3">🎨 ชุดโทนสีสำเร็จรูป (Preset Palettes):</h6>
                <div class="d-grid grid-swatches mb-4">
                    ${presetSwatchesHTML}
                </div>

                <hr class="my-4">

                <h6 class="fw-bold text-dark mb-3">🌈 เลือกสีอิสระด้วยวงล้อสี (Custom Color):</h6>
                <div class="d-flex align-items-center gap-3 p-3 bg-light rounded-3 border">
                    <input type="color" id="customColorPickerInput" class="form-control form-control-color border-0 p-0 rounded-circle cursor-pointer" 
                           style="width: 45px; height: 45px;" value="${savedColor}">
                    <div>
                        <div class="fw-semibold text-dark">จิ้มเลือกสีตามชอบ</div>
                        <small class="text-muted">คลิกที่วงล้อสีเพื่อเลือกสีปุ่มและธีมตามใจคุณ</small>
                    </div>
                </div>

                <div class="mt-4 pt-3 text-center">
                    <button class="btn btn-outline-secondary btn-sm rounded-pill px-4" onclick="window.applyTwoFoodTheme('#ff385c')">
                        <i class="bi bi-arrow-counterclockwise me-1"></i> รีเซ็ตกลับเป็นสีดั้งเดิม
                    </button>
                </div>
            </div>
        `;

        document.body.appendChild(floatBtn);
        document.body.appendChild(offcanvas);

        // Bind color picker change event
        setTimeout(() => {
            const picker = document.getElementById('customColorPickerInput');
            if (picker) {
                picker.addEventListener('input', (e) => {
                    applyThemeColor(e.target.value);
                });
            }
        }, 300);
    });

    // Expose function globally
    window.applyTwoFoodTheme = applyThemeColor;
})();
