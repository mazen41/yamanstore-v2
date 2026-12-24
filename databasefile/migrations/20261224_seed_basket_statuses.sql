-- Seed default purchase basket statuses (idempotent). Staging table was
-- empty, so every basket status dropdown rendered empty.
INSERT IGNORE INTO purchase_basket_statuses (status_key, status_name_en, status_name_ar, is_default) VALUES
('pending','Pending','قيد الانتظار',0),
('ordered','Ordered','تم الطلب',1),
('purchased','Purchased','تم الشراء',0),
('received','Received','تم الاستلام',0),
('under_review','Under review','قيد المراجعة',0),
('approved','Approved','معتمد',0),
('cancelled','Cancelled','ملغي',0),
('rejected','Rejected','مرفوض',0),
('draft','Draft','مسودة',0);
