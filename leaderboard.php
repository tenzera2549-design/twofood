<?php
require_once __DIR__ . '/config.php';
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'condb.php';
$cart_count = 0;
if (!empty($_SESSION['cart'])) {
    foreach ($_SESSION['cart'] as $qty) { $cart_count += $qty; }
}
try {
    $stmt_lb = $conn->query("SELECT o.user_id, COALESCE(u.fullname, o.customer_name, u.phone, 'ไม่ระบุชื่อ') AS display_name, COUNT(DISTINCT o.order_id) AS total_orders, SUM(o.total_amount) AS total_spent FROM orders o LEFT JOIN users u ON o.user_id = u.user_id WHERE o.status != 'cancelled' GROUP BY o.user_id, u.fullname, o.customer_name, u.phone ORDER BY total_spent DESC LIMIT 20");
    $lb_data = $stmt_lb->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    error_log("leaderboard.php query error: " . $e->getMessage());
    $lb_data = [];
}
function lbInitials($n){ $n=trim($n); if(empty($n)) return 'U'; return mb_strtoupper(mb_substr($n,0,1,'UTF-8'),'UTF-8'); }
$top3 = array_slice($lb_data,0,3);
$rest  = array_slice($lb_data,3);
?>
<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0,maximum-scale=1.0">
<title>ลีดเดอร์บอร์ด - TwoFood</title>
<link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700;800&family=Kanit:wght@400;600;700&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
<link rel="stylesheet" href="assets/css/style.css">
<style>
@media(max-width:767px){
html,body{font-family:'Prompt',sans-serif;background:#F4F0FF;overflow-x:hidden;margin:0;padding:0;}
body{padding-bottom:calc(72px + env(safe-area-inset-bottom,0px));}
body::after{content:'';position:fixed;bottom:55px;left:-70px;width:250px;height:250px;background:radial-gradient(circle,rgba(167,139,250,0.16)0%,rgba(236,72,153,0.08)65%,transparent 100%);border-radius:50%;pointer-events:none;z-index:0;}
body::before{content:'';position:fixed;bottom:30px;right:-80px;width:230px;height:230px;background:radial-gradient(circle,rgba(236,72,153,0.12)0%,rgba(167,139,250,0.08)65%,transparent 100%);border-radius:50%;pointer-events:none;z-index:0;}
.lb-desktop{display:none!important;}.lb-mobile{display:block!important;}
.lb-header{background:linear-gradient(135deg,#5B21D8 0%,#7C3AED 100%);padding:12px 16px;display:flex;align-items:center;justify-content:space-between;position:sticky;top:0;z-index:1040;box-shadow:0 4px 18px rgba(91,33,216,0.30);}
.lb-header .brand-link{display:flex;align-items:center;gap:8px;text-decoration:none;}
.lb-header .brand-text{font-family:'Kanit',sans-serif;font-size:1.25rem;font-weight:700;color:#fff;letter-spacing:-0.3px;}
.lb-header .brand-text span{color:#FCD34D;}
.lb-header .header-right{display:flex;align-items:center;gap:8px;}
.lb-header .btn-bell{color:#fff;font-size:1.25rem;text-decoration:none;padding:4px;line-height:1;}
.lb-header .btn-avatar{width:32px;height:32px;background:#FCD34D;color:#1e1b4b;border-radius:50%;font-weight:800;display:flex;align-items:center;justify-content:center;font-size:0.88rem;text-decoration:none;box-shadow:0 2px 8px rgba(252,211,77,0.4);}
.lb-main{padding:16px 14px 0;position:relative;z-index:1;}
.lb-title-row{display:flex;align-items:flex-start;justify-content:space-between;margin-bottom:18px;}
.lb-title-left{display:flex;align-items:center;gap:12px;}
.lb-trophy-wrap{width:52px;height:52px;background:linear-gradient(135deg,#F0EBFF,#FCE7F3);border-radius:16px;display:flex;align-items:center;justify-content:center;font-size:1.6rem;box-shadow:0 4px 14px rgba(124,58,237,0.15);flex-shrink:0;}
.lb-title-text h2{font-size:1.25rem;font-weight:800;color:#1e1b4b;margin:0;line-height:1.1;}
.lb-title-text p{font-size:0.78rem;color:#A78BFA;margin:3px 0 0;display:flex;align-items:center;gap:4px;}
.lb-title-text p::before,.lb-title-text p::after{content:'+';color:#C4B5FD;font-weight:800;font-size:0.7rem;}
.lb-period-btn{background:#fff;border:1.5px solid #EDE9FE;border-radius:999px;padding:6px 12px;font-size:0.78rem;font-weight:700;color:#6D28D9;display:flex;align-items:center;gap:5px;box-shadow:0 2px 8px rgba(109,40,217,0.08);white-space:nowrap;cursor:pointer;}
.lb-podium{display:flex;align-items:flex-end;justify-content:center;gap:10px;margin-bottom:20px;padding:28px 4px 0;animation:podiumFadeIn 0.6s ease both;}
@keyframes podiumFadeIn{from{opacity:0;transform:translateY(20px);}to{opacity:1;transform:translateY(0);}}
.lb-pod-card{flex:1;border-radius:20px;display:flex;flex-direction:column;align-items:center;padding:12px 8px 14px;position:relative;overflow:visible;min-width:0;}
.lb-pod-card.rank-1{background:linear-gradient(160deg,#7C3AED 0%,#EC4899 100%);padding-top:16px;box-shadow:0 10px 32px rgba(124,58,237,0.35);}
.lb-pod-card.rank-2{background:linear-gradient(160deg,#818CF8 0%,#6366F1 100%);box-shadow:0 8px 22px rgba(99,102,241,0.28);}
.lb-pod-card.rank-3{background:linear-gradient(160deg,#F472B6 0%,#EC4899 100%);box-shadow:0 8px 22px rgba(236,72,153,0.28);}
.lb-pod-crown{position:absolute;top:-22px;left:50%;transform:translateX(-50%);font-size:1.4rem;filter:drop-shadow(0 2px 4px rgba(0,0,0,0.2));}
.lb-pod-card.rank-1 .lb-pod-crown{font-size:1.7rem;top:-28px;}
.lb-pod-avatar{width:58px;height:58px;border-radius:50%;border:3px solid rgba(255,255,255,0.7);display:flex;align-items:center;justify-content:center;font-weight:800;font-size:1.3rem;color:#fff;margin-bottom:8px;box-shadow:0 4px 12px rgba(0,0,0,0.15);flex-shrink:0;background:rgba(255,255,255,0.2);}
.lb-pod-card.rank-1 .lb-pod-avatar{width:68px;height:68px;font-size:1.55rem;}
.lb-pod-rank-badge{position:absolute;bottom:-1px;left:50%;transform:translateX(-50%);width:22px;height:22px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-weight:800;font-size:0.72rem;color:#fff;border:2px solid #fff;box-shadow:0 2px 6px rgba(0,0,0,0.2);}
.lb-pod-card.rank-1 .lb-pod-rank-badge{background:#F59E0B;width:26px;height:26px;font-size:0.82rem;bottom:-2px;}
.lb-pod-card.rank-2 .lb-pod-rank-badge{background:#94a3b8;}
.lb-pod-card.rank-3 .lb-pod-rank-badge{background:#b45309;}
.lb-pod-avatar-wrap{position:relative;margin-bottom:6px;}
.lb-pod-name{font-size:0.75rem;font-weight:700;color:#fff;text-align:center;line-height:1.2;margin-bottom:4px;word-break:break-word;max-width:100%;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;}
.lb-pod-card.rank-1 .lb-pod-name{font-size:0.85rem;}
.lb-pod-score{font-size:0.72rem;color:rgba(255,255,255,0.9);display:flex;align-items:center;gap:3px;font-weight:600;}
.lb-pod-score .star-icon{color:#FCD34D;font-size:0.78rem;}
.lb-list-card{background:#fff;border-radius:24px;border:1.5px solid #EDE9FE;box-shadow:0 8px 28px rgba(109,40,217,0.08);overflow:hidden;margin-bottom:20px;animation:listFadeIn 0.5s ease 0.2s both;}
@keyframes listFadeIn{from{opacity:0;transform:translateY(16px);}to{opacity:1;transform:translateY(0);}}
.lb-list-card .lb-empty{padding:32px 20px;text-align:center;color:#A78BFA;font-size:0.9rem;font-weight:600;}
.lb-rank-row{display:flex;align-items:center;gap:12px;padding:12px 16px;border-bottom:1px solid #F5F3FF;background:#fff;transition:background 0.15s ease;}
.lb-rank-row:last-child{border-bottom:none;}
.lb-rank-row:active{background:#F5F3FF;}
.lb-rank-num{width:32px;height:32px;background:#F5F3FF;color:#6D28D9;border-radius:50%;display:flex;align-items:center;justify-content:center;font-weight:800;font-size:0.82rem;flex-shrink:0;}
.lb-row-avatar{width:42px;height:42px;border-radius:50%;border:2px solid #EDE9FE;display:flex;align-items:center;justify-content:center;font-weight:800;font-size:1rem;color:#fff;flex-shrink:0;box-shadow:0 2px 8px rgba(109,40,217,0.12);}
.lb-row-name{flex:1;font-size:0.88rem;font-weight:700;color:#1e1b4b;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}
.lb-row-score{display:flex;align-items:center;gap:4px;font-size:0.82rem;font-weight:700;color:#7C3AED;white-space:nowrap;}
.lb-row-score .star-icon{color:#EC4899;font-size:0.78rem;}
.lb-rank-row.is-me{background:linear-gradient(135deg,#F5F3FF,#FDF2F8);border-left:3px solid #7C3AED;}
.lb-rank-row.is-me .lb-rank-num{background:linear-gradient(135deg,#7C3AED,#EC4899);color:#fff;}
.lb-bottom-nav{position:fixed;bottom:0;left:0;right:0;height:calc(62px + env(safe-area-inset-bottom,0px));background:#fff;border-radius:25px 25px 0 0;box-shadow:0 -4px 24px rgba(109,40,217,0.10);border-top:1px solid #EDE9FE;display:flex;align-items:flex-start;justify-content:space-around;z-index:1050;padding:10px 6px 0;}
.lb-nav-item{display:flex;flex-direction:column;align-items:center;justify-content:center;color:#94a3b8;text-decoration:none;font-size:0.65rem;font-weight:600;position:relative;flex:1;gap:2px;transition:color 0.15s ease;}
.lb-nav-item i{font-size:1.3rem;}
.lb-nav-item.active{color:#7C3AED;font-weight:700;}
.lb-nav-item.active::after{content:'';position:absolute;bottom:-10px;left:50%;transform:translateX(-50%);width:24px;height:3px;background:linear-gradient(135deg,#7C3AED,#EC4899);border-radius:999px;}
.lb-nav-badge{position:absolute;top:-2px;right:18%;background:#ef4444;color:#fff;font-size:0.58rem;font-weight:800;min-width:16px;height:16px;border-radius:999px;display:flex;align-items:center;justify-content:center;padding:0 4px;box-shadow:0 2px 6px rgba(239,68,68,0.4);}
}
@media(max-width:767px){.lb-desktop{display:none!important;}.lb-mobile{display:block!important;}}
@media(min-width:768px){.lb-mobile{display:none!important;}.lb-desktop{display:block!important;}.lb-bottom-nav{display:none!important;}}
</style>
</head>
<body>
<!-- DESKTOP -->
<div class="lb-desktop">
<nav class="navbar navbar-custom sticky-top shadow-sm py-3">
<div class="container">
<a class="navbar-brand navbar-brand-logo" href="index.php"><span class="fs-2">🍔</span><span>Two<span style="color:var(--dark);">Food</span></span></a>
<a href="index.php" class="btn btn-outline-secondary rounded-pill px-4 fw-semibold"><i class="bi bi-arrow-left me-1"></i> กลับหน้าแรก</a>
</div></nav>
<div class="container my-5" style="max-width:760px;">
<h3 class="fw-bold mb-4 border-start border-4 border-warning ps-3">🏆 VIP Leaderboard</h3>
<div class="card border-0 shadow-sm rounded-4 overflow-hidden">
<table class="table align-middle mb-0">
<thead class="table-dark"><tr><th class="py-3 ps-4" style="width:60px;">อันดับ</th><th class="py-3">ชื่อ</th><th class="py-3 text-center">ออเดอร์</th><th class="py-3 text-end pe-4">ยอดสั่ง (฿)</th></tr></thead>
<tbody>
<?php if(!empty($lb_data)): ?>
<?php foreach($lb_data as $i=>$row): $rank=$i+1; ?>
<tr class="<?=($rank<=3)?'table-warning':'';?>"><td class="ps-4 fw-bold"><?=$rank;?></td><td class="fw-semibold"><?=htmlspecialchars($row['display_name']);?></td><td class="text-center"><?=$row['total_orders'];?></td><td class="text-end pe-4 fw-bold text-danger font-monospace"><?=number_format($row['total_spent'],2);?></td></tr>
<?php endforeach; ?>
<?php else: ?>
<tr><td colspan="4" class="text-center py-5 text-muted"><i class="bi bi-trophy fs-2 d-block mb-2 text-warning opacity-75"></i>ยังไม่มีข้อมูลอันดับลูกค้าในระบบ</td></tr>
<?php endif; ?>
</tbody></table></div>
<div class="text-center mt-4"><a href="index.php" class="btn btn-outline-secondary rounded-pill px-4">← กลับหน้าแรก</a></div>
</div>
<footer class="py-4 text-center mt-auto"><small>&copy; <?=date('Y');?> TwoFood.</small></footer>
</div>
<!-- MOBILE -->
<div class="lb-mobile" style="display:none;">
<header class="lb-header">
<a href="index.php" class="brand-link"><span style="font-size:1.5rem;line-height:1;">🍔</span><span class="brand-text">Two<span>Food</span></span></a>
<div class="header-right">
<a href="my_orders.php" class="btn-bell"><i class="bi bi-bell-fill"></i></a>
<?php if(isset($_SESSION['user_id'])): ?>
<a href="profile.php" class="btn-avatar" style="overflow:hidden;">
    <?php if (!empty($_SESSION['profile_image']) && file_exists(__DIR__ . '/uploads/profiles/' . $_SESSION['profile_image'])): ?>
        <img src="uploads/profiles/<?= htmlspecialchars($_SESSION['profile_image']); ?>" style="width:100%;height:100%;object-fit:cover;">
    <?php else: ?>
        <?=lbInitials($_SESSION['fullname']??'U');?>
    <?php endif; ?>
</a>
<?php else: ?>
<a href="login.php" style="background:#fff;color:#5B21D8;border-radius:999px;padding:5px 14px;font-size:0.78rem;font-weight:700;text-decoration:none;">เข้าสู่ระบบ</a>
<?php endif; ?>
</div></header>
<div class="lb-main">
<div class="lb-title-row">
<div class="lb-title-left">
<div class="lb-trophy-wrap">🏆</div>
<div class="lb-title-text"><h2>ลีดเดอร์บอร์ด</h2><p>ผู้ที่มียอดสั่งอาหารสูงสุดในวันนี้</p></div>
</div>
<div class="lb-period-btn"><i class="bi bi-calendar3" style="font-size:0.82rem;"></i> วันนี้ <i class="bi bi-chevron-down" style="font-size:0.7rem;"></i></div>
</div>
<?php if(!empty($top3)): ?>
<div class="lb-podium">
<?php
$po=[];
if(isset($top3[1])) $po[]=['rank'=>2,'data'=>$top3[1]];
if(isset($top3[0])) $po[]=['rank'=>1,'data'=>$top3[0]];
if(isset($top3[2])) $po[]=['rank'=>3,'data'=>$top3[2]];
if(count($top3)===1) $po=[['rank'=>1,'data'=>$top3[0]]];
if(count($top3)===2) $po=[['rank'=>2,'data'=>$top3[1]],['rank'=>1,'data'=>$top3[0]]];
$crowns=[1=>'👑',2=>'🥈',3=>'🥉'];
$avgs=[1=>'linear-gradient(135deg,#a855f7,#7c3aed)',2=>'linear-gradient(135deg,#818CF8,#6366F1)',3=>'linear-gradient(135deg,#F472B6,#EC4899)'];
foreach($po as $pod):
$r=$pod['rank']; $d=$pod['data'];
$me=isset($_SESSION['user_id'])&&$_SESSION['user_id']==$d['user_id'];
?>
<div class="lb-pod-card rank-<?=$r;?>" style="<?=($r===1)?'flex:1.15;':'flex:0.9;';?>">
<div class="lb-pod-crown"><?=$crowns[$r]??'';?></div>
<div class="lb-pod-avatar-wrap">
<div class="lb-pod-avatar" style="background:<?=$avgs[$r];?>;"><?=lbInitials($d['display_name']);?></div>
<div class="lb-pod-rank-badge"><?=$r;?></div>
</div>
<div class="lb-pod-name"><?=htmlspecialchars($d['display_name']);?><?php if($me): ?> <small style="font-size:0.62rem;">(คุณ)</small><?php endif; ?></div>
<div class="lb-pod-score"><i class="bi bi-star-fill star-icon"></i><?=number_format($d['total_spent'],0);?> แต้ม</div>
</div>
<?php endforeach; ?>
</div>
<?php endif; ?>
<div class="lb-list-card">
<?php if(!empty($rest)): ?>
<?php
$avc=[0=>'linear-gradient(135deg,#8b5cf6,#7c3aed)',1=>'linear-gradient(135deg,#06b6d4,#0284c7)',2=>'linear-gradient(135deg,#f59e0b,#d97706)',3=>'linear-gradient(135deg,#10b981,#059669)',4=>'linear-gradient(135deg,#ef4444,#dc2626)',5=>'linear-gradient(135deg,#f472b6,#ec4899)',6=>'linear-gradient(135deg,#a855f7,#9333ea)'];
foreach($rest as $j=>$row):
$rank=$j+4;
$me=isset($_SESSION['user_id'])&&$_SESSION['user_id']==$row['user_id'];
?>
<div class="lb-rank-row <?=$me?'is-me':'';?>">
<div class="lb-rank-num"><?=$rank;?></div>
<div class="lb-row-avatar" style="background:<?=$avc[$j%7];?>;"><?=lbInitials($row['display_name']);?></div>
<div class="lb-row-name"><?=htmlspecialchars($row['display_name']);?><?php if($me): ?><span style="font-size:0.68rem;color:#7C3AED;font-weight:700;"> (คุณ)</span><?php endif; ?></div>
<div class="lb-row-score"><i class="bi bi-star-fill star-icon"></i><?=number_format($row['total_spent'],0);?> แต้ม</div>
</div>
<?php endforeach; ?>
<?php else: ?>
<div class="lb-empty"><i class="bi bi-trophy" style="font-size:2.2rem;display:block;margin-bottom:8px;color:#C4B5FD;"></i>ยังไม่มีข้อมูลเพิ่มเติม</div>
<?php endif; ?>
</div>
</div>
<nav class="lb-bottom-nav">
<a href="index.php" class="lb-nav-item"><i class="bi bi-house-door-fill"></i><span>หน้าแรก</span></a>
<a href="leaderboard.php" class="lb-nav-item active"><i class="bi bi-trophy-fill"></i><span>ลีดเดอร์บอร์ด</span></a>
<a href="cart.php" class="lb-nav-item"><i class="bi bi-cart-fill"></i><span>ตะกร้า</span><?php if($cart_count>0): ?><span class="lb-nav-badge"><?=$cart_count;?></span><?php endif; ?></a>
<?php if(isset($_SESSION['user_id'])): ?>
<a href="profile.php" class="lb-nav-item"><i class="bi bi-person-fill"></i><span>โปรไฟล์</span></a>
<?php else: ?>
<a href="login.php" class="lb-nav-item"><i class="bi bi-box-arrow-in-right"></i><span>เข้าสู่ระบบ</span></a>
<?php endif; ?>
</nav>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>