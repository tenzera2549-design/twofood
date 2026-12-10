-- ==============================================================================
-- TwoFood Privacy Cleanup Script (Data Retention)
-- ลบ/ล้างข้อมูลพิกัด ที่อยู่ และเบอร์จัดส่งของออเดอร์ที่เสร็จสิ้นหรือยกเลิกแล้วเกิน 30 วัน
-- เพื่อความเป็นส่วนตัวและความปลอดภัยของข้อมูลลูกค้า (GDPR / PDPA Compliance)
-- ==============================================================================

UPDATE orders
SET delivery_lat = NULL,
    delivery_lng = NULL,
    delivery_note = NULL,
    delivery_phone = NULL
WHERE delivery_type = 'delivery'
  AND status IN ('completed', 'cancelled')
  AND created_at < NOW() - INTERVAL '30 days'
  AND (delivery_lat IS NOT NULL OR delivery_note IS NOT NULL OR delivery_phone IS NOT NULL);

-- ตรวจสอบจำนวนแถวที่ได้รับการล้างข้อมูล
-- SELECT COUNT(*) AS cleaned_orders FROM orders 
-- WHERE delivery_type = 'delivery' AND status IN ('completed', 'cancelled') AND created_at < NOW() - INTERVAL '30 days';

