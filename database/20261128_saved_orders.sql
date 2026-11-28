ALTER TABLE orders
  MODIFY payment_method ENUM('CASH','CARD','ONLINE') DEFAULT NULL,
  ADD COLUMN paid_at DATETIME DEFAULT NULL,
  ADD INDEX idx_orders_paid (paid_at);

UPDATE orders SET paid_at = created_at
WHERE payment_method IS NOT NULL AND paid_at IS NULL;
