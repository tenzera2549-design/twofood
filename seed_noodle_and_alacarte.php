<?php
/**
 * seed_noodle_and_alacarte.php
 * เพิ่มรายการอาหารหมวดก๋วยเตี๋ยว และ เมนูอาหารตามสั่งลงฐานข้อมูลอัตโนมัติ
 * TwoFood Menu Seeding Engine
 */
if (!isset($conn)) {
    require_once __DIR__ . '/condb.php';
}

try {
    // DDL (ALTER TABLE foods) ย้ายไปอยู่ใน migrations/001_schema_baseline.sql แล้ว — รันใน Supabase ครั้งเดียว

    $upload_dir = __DIR__ . '/uploads/';
    if (!is_dir($upload_dir)) {
        @mkdir($upload_dir, 0777, true);
    }

    // 2. รายการเมนูหมวดก๋วยเตี๋ยว และ อาหารตามสั่ง
    $menu_items = [
        // ==========================================
        // 🍜 หมวดก๋วยเตี๋ยว (Category: noodle)
        // ==========================================
        [
            'name'           => 'ก๋วยเตี๋ยวต้มยำหมูสับ',
            'description'    => 'ก๋วยเตี๋ยวต้มยำมะนาวแท้รสจัดจ้าน หมูสับนุ่ม ลูกชิ้นหมู เกี๊ยวกรอบ โรยถั่วลิสงคั่วหอมๆ',
            'price'          => 45.00,
            'original_price' => 50.00,
            'category'       => 'noodle',
            'image'          => 'https://images.unsplash.com/photo-1569718212165-3a8278d5f624?q=80&w=600&auto=format&fit=crop',
            'local_filename' => 'noodle_tomyum.jpg'
        ],
        [
            'name'           => 'ก๋วยเตี๋ยวเรือน้ำตกหมูตุ๋น',
            'description'    => 'ก๋วยเตี๋ยวเรือน้ำตกสูตรเข้มข้น หอมกลิ่นสมุนไพร หมูตุ๋นเปื่อยนุ่ม ลูกชิ้นแน่นๆ ผักบุ้งกรอบ',
            'price'          => 45.00,
            'original_price' => 50.00,
            'category'       => 'noodle',
            'image'          => 'https://images.unsplash.com/photo-1552611052-33e04de081de?q=80&w=600&auto=format&fit=crop',
            'local_filename' => 'noodle_namtok.jpg'
        ],
        [
            'name'           => 'บะหมี่เกี๊ยวหมูแดงน้ำใส',
            'description'    => 'บะหมี่ไข่เส้นเหนียวนุ่ม เกี๊ยวหมูแน่นคำ หมูแดงย่างเนื้อนุ่ม ซดน้ำซุปกระดูกหมูหวานกลมกล่อม',
            'price'          => 50.00,
            'original_price' => 55.00,
            'category'       => 'noodle',
            'image'          => 'https://images.unsplash.com/photo-1582878826629-29b7ad1cdc43?q=80&w=600&auto=format&fit=crop',
            'local_filename' => 'noodle_bamee.jpg'
        ],
        [
            'name'           => 'ผัดซีอิ๊วหมูนุ่มเส้นใหญ่',
            'description'    => 'เส้นใหญ่คั่วกระทะหอมกลิ่นควัน คะน้าสดกรอบ หมูหมักนุ่มละมุน ผัดซอสสูตรเด็ดกลมกล่อม',
            'price'          => 45.00,
            'original_price' => 50.00,
            'category'       => 'noodle',
            'image'          => 'https://images.unsplash.com/photo-1617093727343-374698b1b08d?q=80&w=600&auto=format&fit=crop',
            'local_filename' => 'noodle_padseeew.jpg'
        ],
        [
            'name'           => 'ราดหน้าหมูนุ่มยอดผัก',
            'description'    => 'เส้นใหญ่ผัดหอมกลิ่นกระทะ น้ำราดหน้าเหนียวข้นกลมกล่อม คะน้ายอดอ่อนกรอบ หมูนุ่มหมักเข้าเนื้อ',
            'price'          => 45.00,
            'original_price' => 50.00,
            'category'       => 'noodle',
            'image'          => 'https://images.unsplash.com/photo-1559847844-5315695dadae?q=80&w=600&auto=format&fit=crop',
            'local_filename' => 'noodle_radna.jpg'
        ],
        [
            'name'           => 'ผัดไทยกุ้งสด',
            'description'    => 'เส้นจันท์เหนียวนุ่ม ผัดซอสมะขามเปียกเข้มข้น กุ้งสดตัวโต เต้าหู้ ถั่วงอก และถั่วลิสงคั่วบดใหม่',
            'price'          => 50.00,
            'original_price' => 60.00,
            'category'       => 'noodle',
            'image'          => 'pad_thai_goong.png',
            'local_filename' => 'pad_thai_goong.png'
        ],

        // ==========================================
        // 🍳 หมวดอาหารตามสั่ง (Category: main)
        // ==========================================
        [
            'name'           => 'ข้าวกะเพราหมูกรอบ',
            'description'    => 'หมูกรอบชิ้นโต หนังกรอบฟู ผัดกะเพราพริกแห้งรสจัดจ้าน หอมใบกะเพรา เสิร์ฟพร้อมข้าวสวยร้อนๆ',
            'price'          => 55.00,
            'original_price' => 65.00,
            'category'       => 'main',
            'image'          => 'pad_kaprao.png',
            'local_filename' => 'pad_kaprao.png'
        ],
        [
            'name'           => 'ข้าวคะน้าหมูกรอบ',
            'description'    => 'ยอดคะน้าสดกรอบ ผัดไฟแดงน้ำมันหอย ใส่หมูกรอบชิ้นโตเคี้ยวเพลิน รสชาติเข้มข้นกลมกล่อม',
            'price'          => 50.00,
            'original_price' => 60.00,
            'category'       => 'main',
            'image'          => 'https://images.unsplash.com/photo-1562967914-608f82629710?q=80&w=600&auto=format&fit=crop',
            'local_filename' => 'khao_kana_moo_grob.jpg'
        ],
        [
            'name'           => 'ข้าวหมูกระเทียมพริกไทย',
            'description'    => 'หมูนุ่มผัดกระเทียมเจียวพริกไทยหอมเตะจมูก ซอสสูตรเฉพาะหวานเค็มกลมกล่อม ทานกับข้าวหอมมะลิร้อนๆ',
            'price'          => 45.00,
            'original_price' => 50.00,
            'category'       => 'main',
            'image'          => 'https://images.unsplash.com/photo-1544025162-d76694265947?q=80&w=600&auto=format&fit=crop',
            'local_filename' => 'khao_moo_kratiem.jpg'
        ],
        [
            'name'           => 'ข้าวผัดพริกแกงหมูกรอบ',
            'description'    => 'พริกแกงเผ็ดสูตรเด็ดเข้มข้น ผัดถั่วฝักยาวกรอบและหมูกรอบ หอมกลิ่นใบมะกรูดซอย รสจัดจ้านถึงใจ',
            'price'          => 50.00,
            'original_price' => 55.00,
            'category'       => 'main',
            'image'          => 'https://images.unsplash.com/photo-1565557623262-b51c2513a641?q=80&w=600&auto=format&fit=crop',
            'local_filename' => 'khao_prik_gang.jpg'
        ],
        [
            'name'           => 'ข้าวผัดหมูโบราณ',
            'description'    => 'ข้าวผัดไข่ร่วนหอมกลิ่นกระทะ ใส่หมูหมักนุ่ม คะน้า มะเขือเทศ หอมใหญ่ บีบมะนาวสดรสชาติคุ้นเคย',
            'price'          => 45.00,
            'original_price' => 50.00,
            'category'       => 'main',
            'image'          => 'khao_pad_moo.png',
            'local_filename' => 'khao_pad_moo.png'
        ],
        [
            'name'           => 'ข้าวไข่เจียวหมูสับทรงเครื่อง',
            'description'    => 'ไข่เจียวฟูกรอบนอกนุ่มใน ใส่หมูสับและต้นหอม ทอดร้อนๆ สีเหลืองทอง เสิร์ฟพร้อมซอสพริกและข้าวสวย',
            'price'          => 35.00,
            'original_price' => 40.00,
            'category'       => 'main',
            'image'          => 'khao_khai_jeaw.jpg',
            'local_filename' => 'khao_khai_jeaw.jpg'
        ],
        [
            'name'           => 'ต้มยำกุ้งน้ำข้น',
            'description'    => 'ต้มยำกุ้งแม่น้ำน้ำข้นรสจัดจ้าน เปรี้ยว เผ็ด เค็ม มัน หอมสมุนไพรไทย ข่า ตะไคร้ ใบมะกรูด เสิร์ฟร้อนๆ',
            'price'          => 65.00,
            'original_price' => 75.00,
            'category'       => 'main',
            'image'          => 'tom_yum_goong.png',
            'local_filename' => 'tom_yum_goong.png'
        ],
        [
            'name'           => 'ข้าวมันไก่ตอนสูตรเด็ด',
            'description'    => 'ข้าวมันหอมนุ่มเรียงเม็ด ไก่ตอนต้มเนื้อฉ่ำ น้ำจิ้มเต้าเจี้ยวสูตรเด็ด พร้อมน้ำซุปฟักหวานกลมกล่อม',
            'price'          => 45.00,
            'original_price' => 50.00,
            'category'       => 'main',
            'image'          => 'khao_man_gai.png',
            'local_filename' => 'khao_man_gai.png'
        ],
    ];

    $stmt_check = $conn->prepare("SELECT food_id, image, category FROM foods WHERE food_name = ? LIMIT 1");
    $stmt_insert = $conn->prepare("
        INSERT INTO foods (food_name, description, price, original_price, image, category, is_available) 
        VALUES (?, ?, ?, ?, ?, ?, 1)
    ");

    foreach ($menu_items as $item) {
        $stmt_check->execute([$item['name']]);
        $existing = $stmt_check->fetch(PDO::FETCH_ASSOC);

        $final_image = $item['image'];
        // ตรวจสอบว่ามีไฟล์รูปภาพใน uploads หรือไม่
        if (str_starts_with($item['image'], 'http')) {
            $dest_file = $upload_dir . $item['local_filename'];
            if (file_exists($dest_file) && filesize($dest_file) > 1000) {
                $final_image = $item['local_filename'];
            } else {
                // พยายามดาวน์โหลดแบบเร็ว (timeout 2s)
                $ctx = stream_context_create([
                    'http' => ['timeout' => 2, 'user_agent' => 'Mozilla/5.0 (TwoFood Seeder)']
                ]);
                $img_data = @file_get_contents($item['image'], false, $ctx);
                if ($img_data !== false && strlen($img_data) > 1000) {
                    @file_put_contents($dest_file, $img_data);
                    $final_image = $item['local_filename'];
                }
            }
        }

        if (!$existing) {
            $stmt_insert->execute([
                $item['name'],
                $item['description'],
                $item['price'],
                $item['original_price'],
                $final_image,
                $item['category']
            ]);
        } else {
            // ถ้ามีอยู่แล้ว ให้อัปเดต category และ image หากของเดิมเป็นค่าว่างหรือไม่ตรง
            $updates = [];
            $params = [];
            if ($existing['category'] !== $item['category'] && $item['category'] === 'noodle') {
                $updates[] = "category = ?";
                $params[] = $item['category'];
            }
            if (empty($existing['image']) || $existing['image'] === 'default.png') {
                $updates[] = "image = ?";
                $params[] = $final_image;
            }
            if (!empty($updates)) {
                $params[] = $existing['food_id'];
                $conn->prepare("UPDATE foods SET " . implode(', ', $updates) . " WHERE food_id = ?")->execute($params);
            }
        }
    }
} catch (Exception $e) {
    error_log("seed_noodle_and_alacarte error: " . $e->getMessage());
}
