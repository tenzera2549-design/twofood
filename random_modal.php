<!-- ==================== Global Random Food Modal ==================== -->
<!-- Include this file in any page, then call startGlobalRandom() -->

<div class="modal fade" id="globalRandomModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content rounded-4 border-0 shadow-lg overflow-hidden">
            <div class="modal-header text-white border-0 py-3" style="background: linear-gradient(135deg, #6d28d9, #7c3aed);">
                <h5 class="modal-title fw-bold m-0">
                    <i class="bi bi-dice-5-fill me-2"></i> สุ่มเมนูอาหารทานวันนี้
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body text-center p-4">
                <!-- Spinning View -->
                <div id="grSpinnerBox" class="py-4">
                    <div class="spinner-border mb-3" style="width:3.5rem;height:3.5rem;color:#7c3aed;" role="status"></div>
                    <h4 id="grSpinnerText" class="fw-bold text-dark mb-2">กำลังเลือกเมนูอร่อยๆ...</h4>
                    <img id="grSpinnerImage"
                         src="https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=500&auto=format&fit=crop"
                         class="rounded-4 shadow-sm my-2"
                         style="width:140px;height:140px;object-fit:cover;transition:all 0.1s ease;"
                         alt="กำลังสุ่ม">
                </div>
                <!-- Result View -->
                <div id="grResultBox" class="d-none">
                    <div class="badge bg-warning text-dark px-3 py-2 rounded-pill fs-6 mb-3 shadow-sm">
                        🎉 เมนูที่คุณได้ทานวันนี้คือ!
                    </div>
                    <div class="card border-0 shadow-sm rounded-4 overflow-hidden mb-3">
                        <img id="grResultImage" src="" class="card-img-top" style="height:200px;object-fit:cover;" alt="" onerror="this.onerror=null;this.src='<?= htmlspecialchars(FOOD_IMAGE_PLACEHOLDER); ?>';">
                        <div class="card-body p-4 text-start">
                            <h4 id="grResultTitle" class="fw-bold text-dark mb-1"></h4>
                            <p id="grResultDesc" class="text-muted small mb-3"></p>
                            <div class="fs-3 fw-bold" style="color:#7c3aed;" id="grResultPrice"></div>
                        </div>
                    </div>
                    <div class="d-grid gap-2">
                        <button id="grAddCartBtn" type="button" onclick="grAddWinnerToCart()"
                           class="btn py-3 fs-5 fw-bold rounded-pill shadow text-white border-0"
                           style="background:linear-gradient(135deg,#7c3aed,#6d28d9);cursor:pointer;">
                            <i class="bi bi-cart-plus-fill me-2"></i> เพิ่มลงตะกร้าทันที!
                        </button>
                        <button type="button" class="btn btn-outline-secondary rounded-pill py-2 fw-semibold" onclick="grSpin()">
                            <i class="bi bi-arrow-clockwise me-1"></i> สุ่มใหม่อีกรอบ
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/storage.php'; ?>
<script>
(function () {
    const GR_FOOD_IMG_BASE = <?= json_encode(get_food_image_base_url()); ?>;
    const GR_FOOD_PLACEHOLDER = <?= json_encode(FOOD_IMAGE_PLACEHOLDER); ?>;
    function grResolveFoodImg(foodOrImg) {
        if (foodOrImg && typeof foodOrImg === 'object') {
            if (foodOrImg.image_url) return foodOrImg.image_url;
            foodOrImg = foodOrImg.image;
        }
        if (!foodOrImg) return GR_FOOD_PLACEHOLDER;
        if (foodOrImg.startsWith('http://') || foodOrImg.startsWith('https://')) return foodOrImg;
        return GR_FOOD_IMG_BASE.replace(/\/+$/, '') + '/' + encodeURIComponent(String(foodOrImg).split('/').pop());
    }
    let _grFoods = null;
    let _grModal = null;
    let _grWinnerFoodId = null;

    // Load food list once via API
    function grLoadFoods(callback) {
        if (_grFoods !== null) { callback(_grFoods); return; }
        fetch('api_foods.php')
            .then(r => r.json())
            .then(data => { _grFoods = data; callback(data); })
            .catch(() => { _grFoods = []; callback([]); });
    }

    // Open modal and start spinning
    window.startGlobalRandom = function () {
        grLoadFoods(function (foods) {
            if (!foods || foods.length === 0) {
                alert('ไม่มีเมนูในระบบเลย');
                return;
            }
            if (!_grModal) {
                _grModal = new bootstrap.Modal(document.getElementById('globalRandomModal'));
            }
            _grModal.show();
            grSpin(foods);
        });
    };

    window.grSpin = function (pool) {
        if (!pool) pool = _grFoods;
        if (!pool || pool.length === 0) return;

        document.getElementById('grSpinnerBox').classList.remove('d-none');
        document.getElementById('grResultBox').classList.add('d-none');

        let counter = 0;
        const maxCycles = 22;
        const timer = setInterval(() => {
            const idx = Math.floor(Math.random() * pool.length);
            const food = pool[idx];
            document.getElementById('grSpinnerText').innerText = food.food_name;
            document.getElementById('grSpinnerImage').src = grResolveFoodImg(food);
            counter++;
            if (counter >= maxCycles) {
                clearInterval(timer);
                grShowWinner(food);
            }
        }, 80);
    };

    function grShowWinner(food) {
        _grWinnerFoodId = food.food_id;
        document.getElementById('grSpinnerBox').classList.add('d-none');
        document.getElementById('grResultImage').src = grResolveFoodImg(food);
        document.getElementById('grResultTitle').innerText = food.food_name;
        document.getElementById('grResultDesc').innerText = food.description || 'อาหารอร่อย สดใหม่ ทำสดๆ ร้อนๆ ทุกวัน';
        document.getElementById('grResultPrice').innerText = parseFloat(food.price).toFixed(2) + ' ฿';
        document.getElementById('grResultBox').classList.remove('d-none');
    }

    window.grAddWinnerToCart = function () {
        if (!_grWinnerFoodId) {
            console.warn('No winner food selected');
            return;
        }
        fetch('cart_update.php?id=' + _grWinnerFoodId + '&action=add')
            .then(r => r.json())
            .then(data => {
                if (data && data.ok) {
                    const modalEl = document.getElementById('globalRandomModal');
                    if (modalEl) {
                        const modalInst = bootstrap.Modal.getInstance(modalEl) || _grModal;
                        if (modalInst) modalInst.hide();
                    }
                    window.dispatchEvent(new CustomEvent('cartUpdated', { detail: data }));
                    if (window.location.pathname.endsWith('cart.php') || window.location.pathname.includes('cart.php')) {
                        window.location.reload();
                    } else if (typeof showToastNotification === 'function') {
                        showToastNotification('เพิ่มอาหารลงตะกร้าเรียบร้อยแล้ว! 🛒');
                    }
                }
            })
            .catch(err => console.error('Error adding to cart:', err));
    };
})();
</script>
