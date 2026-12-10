-- ==============================================================================
-- TwoFood Delivery Migration
-- กรุณารันคำสั่ง SQL นี้ใน SQL Editor ของ Supabase หรือ PostgreSQL Client
-- ==============================================================================

-- 1. เพิ่มคอลัมน์สำหรับการจัดส่งในตาราง orders
ALTER TABLE orders ADD COLUMN IF NOT EXISTS delivery_type VARCHAR(10) NOT NULL DEFAULT 'pickup';
ALTER TABLE orders ADD COLUMN IF NOT EXISTS delivery_lat NUMERIC(10, 7) DEFAULT NULL;
ALTER TABLE orders ADD COLUMN IF NOT EXISTS delivery_lng NUMERIC(10, 7) DEFAULT NULL;
ALTER TABLE orders ADD COLUMN IF NOT EXISTS delivery_note TEXT DEFAULT NULL;
ALTER TABLE orders ADD COLUMN IF NOT EXISTS delivery_phone VARCHAR(20) DEFAULT NULL;
ALTER TABLE orders ADD COLUMN IF NOT EXISTS delivery_fee NUMERIC(10, 2) NOT NULL DEFAULT 0.00;

-- 2. เพิ่ม Constraints ตรวจสอบความถูกต้องของข้อมูล
DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint WHERE conname = 'chk_orders_delivery_type'
    ) THEN
        ALTER TABLE orders ADD CONSTRAINT chk_orders_delivery_type 
            CHECK (delivery_type IN ('pickup', 'delivery'));
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint WHERE conname = 'chk_orders_delivery_note_len'
    ) THEN
        ALTER TABLE orders ADD CONSTRAINT chk_orders_delivery_note_len 
            CHECK (char_length(delivery_note) <= 300);
    END IF;
END $$;

-- 3. ตรวจสอบ Row Level Security (RLS)
-- หากคุณเปิดใช้งาน RLS ในตาราง orders บน Supabase:
-- คอลัมน์ที่เพิ่มใหม่นี้จะอยู่ใต้ตารางเดิม โปรดตรวจสอบ Policy ให้แน่ใจว่า:
-- - ผู้ใช้ทั่วไป (authenticated) สามารถ INSERT และ SELECT ออเดอร์ที่เป็นของตนเอง (WHERE user_id = auth.uid())
-- - แอดมิน/ห้องครัว (kitchen/admin) สามารถ SELECT ออเดอร์ทั้งหมดเพื่อดูข้อมูลจัดส่งได้
-- ==============================================================================

