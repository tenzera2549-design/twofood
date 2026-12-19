-- =============================================================================
-- TwoFood — Migration 001: Schema Baseline
-- รันใน Supabase SQL Editor (หรือ psql) ครั้งเดียว
-- ปลอดภัย: ทุก statement ใช้ IF NOT EXISTS / ADD COLUMN IF NOT EXISTS
-- ชนิดเวลา: TIMESTAMPTZ (ไม่ใช้ DATETIME ซึ่งเป็น MySQL syntax)
-- =============================================================================

-- ---------------------------------------------------------------------------
-- ตาราง: orders — คอลัมน์เสริมสำหรับ checkout flow
-- ---------------------------------------------------------------------------
ALTER TABLE orders ADD COLUMN IF NOT EXISTS customer_name    VARCHAR(255)   DEFAULT NULL;
ALTER TABLE orders ADD COLUMN IF NOT EXISTS slip_image       VARCHAR(255)   DEFAULT NULL;
ALTER TABLE orders ADD COLUMN IF NOT EXISTS slip_verified_at TIMESTAMPTZ    DEFAULT NULL;
ALTER TABLE orders ADD COLUMN IF NOT EXISTS payment_ref      VARCHAR(100)   DEFAULT NULL;

-- ---------------------------------------------------------------------------
-- ตาราง: orders — คอลัมน์ระบบจัดส่ง (delivery feature)
-- ---------------------------------------------------------------------------
ALTER TABLE orders ADD COLUMN IF NOT EXISTS delivery_type    VARCHAR(20)    DEFAULT 'pickup';
ALTER TABLE orders ADD COLUMN IF NOT EXISTS delivery_lat     NUMERIC(10,7)  DEFAULT NULL;
ALTER TABLE orders ADD COLUMN IF NOT EXISTS delivery_lng     NUMERIC(10,7)  DEFAULT NULL;
ALTER TABLE orders ADD COLUMN IF NOT EXISTS delivery_note    TEXT           DEFAULT NULL;
ALTER TABLE orders ADD COLUMN IF NOT EXISTS delivery_phone   VARCHAR(20)    DEFAULT NULL;
ALTER TABLE orders ADD COLUMN IF NOT EXISTS delivery_fee     NUMERIC(10,2)  DEFAULT 0.00;
ALTER TABLE orders ADD COLUMN IF NOT EXISTS delivery_village VARCHAR(100)   DEFAULT NULL;
ALTER TABLE orders ADD COLUMN IF NOT EXISTS slip_status      VARCHAR(50)    DEFAULT NULL;

-- ---------------------------------------------------------------------------
-- ตาราง: foods — คอลัมน์หมวดหมู่และราคาต้น
-- ---------------------------------------------------------------------------
ALTER TABLE foods ADD COLUMN IF NOT EXISTS category       VARCHAR(50)    NOT NULL DEFAULT 'main';
ALTER TABLE foods ADD COLUMN IF NOT EXISTS original_price NUMERIC(10,2)  DEFAULT NULL;
ALTER TABLE foods ADD COLUMN IF NOT EXISTS is_available   INTEGER        DEFAULT 1;

-- ---------------------------------------------------------------------------
-- ตาราง: users — คอลัมน์รูปโปรไฟล์
-- ---------------------------------------------------------------------------
ALTER TABLE users ADD COLUMN IF NOT EXISTS profile_image VARCHAR(255) DEFAULT NULL;

-- ---------------------------------------------------------------------------
-- ตาราง: combo_items — รายการสินค้าในเซ็ต/คอมโบ
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS combo_items (
    id            SERIAL  PRIMARY KEY,
    combo_food_id INTEGER NOT NULL REFERENCES foods(food_id) ON DELETE CASCADE,
    item_food_id  INTEGER NOT NULL REFERENCES foods(food_id) ON DELETE CASCADE
);

-- ---------------------------------------------------------------------------
-- ⚠️  RLS Reminder — ตรวจใน Supabase Dashboard > Authentication > Policies
-- ---------------------------------------------------------------------------
-- orders        : ลูกค้าอ่านได้เฉพาะ row ของตัวเอง (user_id = auth.uid())
--                 admin/kitchen อ่าน/เขียนได้ทุก row
-- orders.slip_* : ลูกค้าเขียนได้เฉพาะ row ของตัวเอง
-- foods         : ลูกค้าอ่านได้, admin เท่านั้นที่เขียนได้
-- users.profile_image : ผู้ใช้แก้ได้เฉพาะ row ของตัวเอง
-- combo_items   : ลูกค้าอ่านได้, admin เท่านั้นที่เขียนได้
-- ---------------------------------------------------------------------------
