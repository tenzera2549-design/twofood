<?php
session_start();
require_once 'condb.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.php");
    exit();
}

$period = $_GET['period'] ?? 'today';
switch ($period) {
    case 'today':  $where_date = "AND DATE(o.created_at) = CURDATE()"; $period_label = 'วันนี้'; break;
    case 'week':   $where_date = "AND o.created_at >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)"; $period_label = '7 วันล่าสุด'; break;
    case 'month':  $where_date = "AND MONTH(o.created_at) = MONTH(CURDATE()) AND YEAR(o.created_at) = YEAR(CURDATE())"; $period_label = 'เดือนนี้'; break;
    default: $where_date = ""; $period_label = 'ทั้งหมด'; $period = 'all'; break;
}

$stmt_total = $conn->query("SELECT SUM(total_amount) FROM orders o WHERE o.status NOT IN ('cancelled') $where_date");
$period_total = (float)($stmt_total->fetchColumn() ?? 0);
$stmt_cnt = $conn->query("SELECT COUNT(*) FROM orders o WHERE 1=1 $where_date");
$period_orders = (int)($stmt_cnt->fetchColumn() ?? 0);
$stmt_cnt_done = $conn->query("SELECT COUNT(*) FROM orders o WHERE o.status = 'completed' $where_date");
$period_done = (int)($stmt_cnt_done->fetchColumn() ?? 0);
$stmt_cnt_cancel = $conn->query("SELECT COUNT(*) FROM orders o WHERE o.status = 'cancelled' $where_date");
$period_cancelled = (int)($stmt_cnt_cancel->fetchColumn() ?? 0);

$stmt_by_status = $conn->query("SELECT status, COUNT(*) as cnt, SUM(total_amount) as total FROM orders o WHERE 1=1 $where_date GROUP BY status ORDER BY cnt DESC");
$by_status = $stmt_by_status->fetchAll(PDO::FETCH_ASSOC);

$stmt_daily = $conn->query("SELECT DATE_FORMAT(created_at, '%d/%m') as day_label, SUM(total_amount) as total, COUNT(*) as cnt FROM orders WHERE status NOT IN ('cancelled') AND created_at >= DATE_SUB(CURDATE(), INTERVAL 30 DAY) GROUP BY DATE(created_at) ORDER BY DATE(created_at) ASC");
$daily_data = $stmt_daily->fetchAll(PDO::FETCH_ASSOC);

$stmt_orders = $conn->query("SELECT o.order_id, o.status, o.total_amount, o.created_at, COALESCE(u.fullname, o.customer_name, 'ลูกค้าทั่วไป') AS customer_name FROM orders o LEFT JOIN users u ON o.user_id = u.user_id WHERE 1=1 $where_date ORDER BY o.created_at DESC LIMIT 50");
$orders_list = $stmt_orders->fetchAll(PDO::FETCH_ASSOC);

$stmt_top = $conn->query("SELECT f.food_name, SUM(od.quantity) as qty, SUM(od.quantity * od.price) as revenue FROM order_details od JOIN foods f ON od.food_id = f.food_id JOIN orders o ON od.order_id = o.order_id WHERE o.status NOT IN ('cancelled') $where_date GROUP BY od.food_id ORDER BY revenue DESC LIMIT 5");
$top_foods = $stmt_top->fetchAll(PDO::FETCH_ASSOC);

$status_labels = [
    'pending'   => ['label' => '⏳ รอดำเนินการ', 'color' => '#f59e0b'],
    'paid'      => ['label' => '💳 รอตรวจสลิป',  'color' => '#6366f1'],
    'cooking'   => ['label' => '🍳 กำลังทำ',     'color' => '#3b82f6'],
    'completed' => ['label' => '✅ เสร็จแล้ว',   'color' => '#10b981'],
    'cancelled' => ['label' => '❌ ยกเลิก',      'color' => '#ef4444'],
];
?>
<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>💰 สรุปการเงิน - TwoFood Admin</title>
<link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<style>
* { font-family: 'Prompt', sans-serif; }
body { background: #f0f4f8; min-height: 100vh; }
.finance-topbar { background: linear-gradient(135deg, #0f172a, #1e293b); color: #fff; padding: 14px 0; position: sticky; top: 0; z-index: 999; box-shadow: 0 4px 16px rgba(0,0,0,.25); }
.topbar-brand { font-size: 1.1rem; font-weight: 800; color: #fff; text-decoration: none; display: flex; align-items: center; gap: 8px; }
.topbar-brand:hover { color: #fbbf24; }
.period-btn { padding: 7px 18px; border-radius: 999px; border: 1.5px solid rgba(255,255,255,.2); background: transparent; color: rgba(255,255,255,.7); font-size: .82rem; font-weight: 600; cursor: pointer; transition: all .2s; font-family: 'Prompt', sans-serif; text-decoration: none; display: inline-block; }
.period-btn:hover { background: rgba(255,255,255,.12); color: #fff; }
.period-btn.active { background: #ef4444; border-color: #ef4444; color: #fff; box-shadow: 0 4px 14px rgba(239,68,68,.35); }
.stat-card { background: #fff; border-radius: 20px; padding: 22px 20px; box-shadow: 0 4px 16px rgba(0,0,0,.06); border: 1.5px solid #f1f5f9; transition: transform .2s, box-shadow .2s; }
.stat-card:hover { transform: translateY(-3px); box-shadow: 0 8px 24px rgba(0,0,0,.1); }
.stat-icon { width: 48px; height: 48px; border-radius: 14px; display: flex; align-items: center; justify-content: center; font-size: 1.3rem; margin-bottom: 10px; }
.stat-icon.green { background: #d1fae5; color: #059669; }
.stat-icon.blue  { background: #dbeafe; color: #2563eb; }
.stat-icon.orange{ background: #fed7aa; color: #ea580c; }
.stat-icon.red   { background: #fee2e2; color: #dc2626; }
.stat-value { font-size: 1.85rem; font-weight: 800; color: #0f172a; line-height: 1.1; }
.stat-label { font-size: .78rem; color: #64748b; font-weight: 600; margin-bottom: 4px; }
.chart-card { background: #fff; border-radius: 20px; padding: 20px 22px; box-shadow: 0 4px 16px rgba(0,0,0,.06); border: 1.5px solid #f1f5f9; }
.chart-title { font-size: .95rem; font-weight: 700; color: #0f172a; margin-bottom: 16px; display: flex; align-items: center; gap: 8px; }
.order-table th { font-size: .76rem; font-weight: 700; color: #64748b; border-bottom: 2px solid #f1f5f9; padding: 9px 12px; background: #f8fafc; }
.order-table td { font-size: .83rem; padding: 9px 12px; vertical-align: middle; border-bottom: 1px solid #f8fafc; }
.order-table tr:hover td { background: #fafbfc; }
.sbadge { display: inline-flex; align-items: center; gap: 4px; padding: 3px 10px; border-radius: 999px; font-size: .7rem; font-weight: 700; }
.s-pending   { background: #fef3c7; color: #92400e; }
.s-paid      { background: #ede9fe; color: #6d28d9; }
.s-cooking   { background: #dbeafe; color: #1e40af; }
.s-completed { background: #d1fae5; color: #065f46; }
.s-cancelled { background: #fee2e2; color: #991b1b; }
.food-bar-row { display: flex; align-items: center; gap: 10px; margin-bottom: 10px; }
.food-bar-label { font-size: .82rem; font-weight: 600; min-width: 110px; color: #334155; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.food-bar-track { flex: 1; background: #f1f5f9; border-radius: 999px; height: 9px; overflow: hidden; }
.food-bar-fill { height: 100%; border-radius: 999px; background: linear-gradient(90deg, #ef4444, #f97316); }
.food-bar-val { font-size: .76rem; color: #64748b; font-weight: 600; white-space: nowrap; min-width: 60px; text-align: right; }
</style>
</head>
<body>
<div class="finance-topbar">
  <div class="container d-flex align-items-center justify-content-between flex-wrap gap-2">
    <a href="admin_dashboard.php" class="topbar-brand"><i class="bi bi-arrow-left-circle text-warning"></i> 💰 สรุปการเงิน <span class="badge bg-warning text-dark ms-1" style="font-size:.65rem;">Finance</span></a>
    <div class="d-flex align-items-center gap-2 flex-wrap">
      <a href="?period=today"  class="period-btn <?= $period==='today'  ? 'active':'' ?>">📅 วันนี้</a>
      <a href="?period=week"   class="period-btn <?= $period==='week'   ? 'active':'' ?>">📆 7 วัน</a>
      <a href="?period=month"  class="period-btn <?= $period==='month'  ? 'active':'' ?>">🗓️ เดือนนี้</a>
      <a href="?period=all"    class="period-btn <?= $period==='all'    ? 'active':'' ?>">🌐 ทั้งหมด</a>
    </div>
    <a href="logout.php" class="btn btn-outline-light btn-sm rounded-pill px-3"><i class="bi bi-box-arrow-right"></i> ออกจากระบบ</a>
  </div>
</div>

<div class="container my-4">
  <div class="mb-4">
    <h4 class="fw-bold text-dark m-0">📊 รายงานสรุปการเงิน <span class="text-danger">(<?= $period_label ?>)</span></h4>
    <small class="text-muted">ข้อมูล ณ <?= date('d/m/Y H:i') ?> น.</small>
  </div>

  <!-- Stat Cards -->
  <div class="row g-3 mb-4">
    <div class="col-6 col-lg-3">
      <div class="stat-card">
        <div class="stat-icon green"><i class="bi bi-cash-coin"></i></div>
        <div class="stat-label">รายได้รวม (<?= $period_label ?>)</div>
        <div class="stat-value text-success"><?= number_format($period_total, 2) ?></div>
        <div class="text-muted small mt-1">บาท</div>
      </div>
    </div>
    <div class="col-6 col-lg-3">
      <div class="stat-card">
        <div class="stat-icon blue"><i class="bi bi-bag-check-fill"></i></div>
        <div class="stat-label">ออเดอร์ทั้งหมด</div>
        <div class="stat-value"><?= number_format($period_orders) ?></div>
        <div class="text-muted small mt-1">รายการ</div>
      </div>
    </div>
    <div class="col-6 col-lg-3">
      <div class="stat-card">
        <div class="stat-icon orange"><i class="bi bi-check-circle-fill"></i></div>
        <div class="stat-label">ออเดอร์เสร็จสิ้น</div>
        <div class="stat-value text-success"><?= number_format($period_done) ?></div>
        <div class="text-muted small mt-1">รายการ</div>
      </div>
    </div>
    <div class="col-6 col-lg-3">
      <div class="stat-card">
        <div class="stat-icon red"><i class="bi bi-x-circle-fill"></i></div>
        <div class="stat-label">ออเดอร์ยกเลิก</div>
        <div class="stat-value text-danger"><?= number_format($period_cancelled) ?></div>
        <div class="text-muted small mt-1">รายการ</div>
      </div>
    </div>
  </div>

  <!-- Charts Row -->
  <div class="row g-3 mb-4">
    <div class="col-12 col-lg-8">
      <div class="chart-card">
        <div class="chart-title"><i class="bi bi-bar-chart-line-fill text-primary"></i> รายได้รายวัน (30 วันล่าสุด)</div>
        <canvas id="revenueChart" height="95"></canvas>
      </div>
    </div>
    <div class="col-12 col-lg-4">
      <div class="chart-card h-100">
        <div class="chart-title"><i class="bi bi-pie-chart-fill text-danger"></i> แยกตามสถานะ</div>
        <?php if (!empty($by_status)): ?>
        <canvas id="statusChart"></canvas>
        <?php else: ?>
        <div class="text-center text-muted py-4"><i class="bi bi-inbox fs-1 d-block mb-2"></i>ยังไม่มีข้อมูล</div>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- Top Foods + Order Table -->
  <div class="row g-3 mb-4">
    <div class="col-12 col-lg-4">
      <div class="chart-card h-100">
        <div class="chart-title"><i class="bi bi-fire text-danger"></i> 5 เมนูทำรายได้สูงสุด</div>
        <?php if (!empty($top_foods)):
          $max_rev = max(array_column($top_foods, 'revenue')) ?: 1;
          foreach ($top_foods as $idx => $tf):
            $pct = ($tf['revenue'] / $max_rev) * 100;
        ?>
        <div class="food-bar-row">
          <div class="food-bar-label" title="<?= htmlspecialchars($tf['food_name']) ?>"><?= ['🥇','🥈','🥉','4️⃣','5️⃣'][$idx] ?> <?= htmlspecialchars($tf['food_name']) ?></div>
          <div class="food-bar-track"><div class="food-bar-fill" style="width:<?= round($pct) ?>%"></div></div>
          <div class="food-bar-val"><?= number_format($tf['revenue'], 0) ?> ฿</div>
        </div>
        <?php endforeach; else: ?>
        <div class="text-center text-muted py-4"><i class="bi bi-inbox fs-1 d-block mb-2"></i>ยังไม่มีข้อมูล</div>
        <?php endif; ?>
      </div>
    </div>
    <div class="col-12 col-lg-8">
      <div class="chart-card">
        <div class="chart-title"><i class="bi bi-receipt-cutoff"></i> รายการออเดอร์ล่าสุด (<?= $period_label ?>)</div>
        <div class="table-responsive">
          <table class="table order-table mb-0">
            <thead><tr><th>#</th><th>ลูกค้า</th><th>วันที่</th><th>สถานะ</th><th class="text-end">ยอด (฿)</th></tr></thead>
            <tbody>
              <?php if (!empty($orders_list)): foreach ($orders_list as $ord):
                $s = $ord['status'];
                $slabel = $status_labels[$s]['label'] ?? $s;
              ?>
              <tr>
                <td class="fw-bold text-danger font-monospace">#<?= $ord['order_id'] ?></td>
                <td><?= htmlspecialchars($ord['customer_name']) ?></td>
                <td class="text-muted"><?= date('d/m H:i', strtotime($ord['created_at'])) ?></td>
                <td><span class="sbadge s-<?= $s ?>"><?= $slabel ?></span></td>
                <td class="text-end fw-bold font-monospace"><?= number_format($ord['total_amount'], 2) ?></td>
              </tr>
              <?php endforeach; else: ?>
              <tr><td colspan="5" class="text-center text-muted py-4">ไม่มีออเดอร์ในช่วงเวลานี้</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
<?php if (!empty($daily_data)): ?>
new Chart(document.getElementById('revenueChart').getContext('2d'), {
  type: 'bar',
  data: {
    labels: <?= json_encode(array_column($daily_data, 'day_label')) ?>,
    datasets: [{ label: 'รายได้ (฿)', data: <?= json_encode(array_map(fn($r) => round($r['total'], 2), $daily_data)) ?>, backgroundColor: 'rgba(239,68,68,0.75)', borderRadius: 8, borderSkipped: false }]
  },
  options: { responsive: true, plugins: { legend: { display: false } }, scales: { y: { ticks: { callback: v => v.toLocaleString() + ' ฿' }, grid: { color: '#f1f5f9' } }, x: { grid: { display: false } } } }
});
<?php endif; ?>
<?php if (!empty($by_status)): ?>
new Chart(document.getElementById('statusChart').getContext('2d'), {
  type: 'doughnut',
  data: {
    labels: <?= json_encode(array_map(fn($r) => $status_labels[$r['status']]['label'] ?? $r['status'], $by_status)) ?>,
    datasets: [{ data: <?= json_encode(array_column($by_status, 'cnt')) ?>, backgroundColor: <?= json_encode(array_map(fn($r) => $status_labels[$r['status']]['color'] ?? '#94a3b8', $by_status)) ?>, borderWidth: 2, borderColor: '#fff' }]
  },
  options: { responsive: true, cutout: '58%', plugins: { legend: { position: 'bottom', labels: { font: { family: 'Prompt', size: 11 }, padding: 10 } } } }
});
<?php endif; ?>
</script>
</body>
</html>
