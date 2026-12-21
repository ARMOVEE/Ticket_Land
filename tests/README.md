# Tes regresi konkurensi

Tes ini memerlukan basis data MySQL/MariaDB yang sudah memiliki skema terbaru, termasuk kolom `orders.checkout_token` dari migrasi `database/migrations/20261221_add_checkout_token_to_orders.sql`.

Contoh pemakaian pada basis data uji lokal:

```bash
# Instalasi baru
mysql -h 127.0.0.1 -P 3306 -u root < database/schema.sql

# Atau basis data lama: jalankan migrasi sekali
mysql -h 127.0.0.1 -P 3306 -u root db_ticketland < database/migrations/20261221_add_checkout_token_to_orders.sql

TEST_DB_HOST=127.0.0.1 TEST_DB_PORT=3306 TEST_DB_NAME=db_ticketland \
TEST_DB_USER=root TEST_DB_PASS= php tests/concurrency_regression.php
```

Jalankan hanya pada basis data uji. Skrip membuat data event, kategori tiket, pesanan, tiket, dan hold dengan kode acak, lalu tidak menghapus data lain. Ekstensi PHP `pcntl` diperlukan untuk menjalankan proses anak yang berkonkurensi.
