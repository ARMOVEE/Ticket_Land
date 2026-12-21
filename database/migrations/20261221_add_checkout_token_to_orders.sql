-- Tambahkan kunci idempotensi pembayaran berbasis checkout_token.
-- Jalankan sekali pada basis data yang sudah ada sebelum memakai kode baru.
ALTER TABLE orders
  ADD COLUMN checkout_token VARCHAR(64) DEFAULT NULL AFTER cancel_code,
  ADD UNIQUE KEY uq_orders_checkout_token (checkout_token);
