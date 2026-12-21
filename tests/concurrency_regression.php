<?php

declare(strict_types=1);

/**
 * Tes regresi konkurensi untuk Order.
 *
 * Jalankan pada basis data uji yang SUDAH memiliki skema terbaru:
 *   TEST_DB_HOST=127.0.0.1 TEST_DB_PORT=3306 TEST_DB_NAME=db_ticketland \
 *   TEST_DB_USER=root TEST_DB_PASS= php tests/concurrency_regression.php
 *
 * Skrip ini membuat fixture unik dan tidak menghapus data lain.
 * Membutuhkan ekstensi pcntl untuk forking.
 */

require_once __DIR__ . '/../app/core/Database.php';
require_once __DIR__ . '/../app/core/Model.php';
require_once __DIR__ . '/../app/models/Order.php';

use App\Models\Order;

$cfg = [
    'host' => getenv('TEST_DB_HOST') ?: '127.0.0.1',
    'port' => getenv('TEST_DB_PORT') ?: '3306',
    'name' => getenv('TEST_DB_NAME') ?: 'db_ticketland',
    'user' => getenv('TEST_DB_USER') ?: 'root',
    'pass' => getenv('TEST_DB_PASS') ?: '',
];

function testPdo(array $cfg): PDO
{
    $pdo = new PDO(
        sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $cfg['host'],
            $cfg['port'],
            $cfg['name']
        ),
        $cfg['user'],
        $cfg['pass'],
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
    $pdo->exec('SET time_zone = ' . $pdo->quote(date('P')));
    return $pdo;
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }
    echo 'PASS: ' . $message . PHP_EOL;
}

/**
 * Jalankan $worker($index) di beberapa proses anak yang dilepas bersamaan.
 * Setiap anak harus membuat koneksi PDO baru sendiri karena koneksi tidak aman dibagi setelah fork.
 */
function runConcurrent(int $workers, callable $worker): array
{
    $dir = sys_get_temp_dir() . '/ticketland_test_' . getmypid() . '_' . bin2hex(random_bytes(4));
    if (!mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('Gagal membuat direktori hasil tes.');
    }

    $pids = [];
    for ($i = 0; $i < $workers; $i++) {
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('pcntl_fork gagal.');
        }
        if ($pid === 0) {
            try {
                file_put_contents("{$dir}/ready_{$i}", '1');
                $deadline = microtime(true) + 15;
                while (!file_exists("{$dir}/go") && microtime(true) < $deadline) {
                    usleep(1000);
                }

                $result = $worker($i);
                file_put_contents(
                    "{$dir}/result_{$i}.json",
                    json_encode(['ok' => true, 'result' => $result])
                );
            } catch (Throwable $e) {
                file_put_contents(
                    "{$dir}/result_{$i}.json",
                    json_encode(['ok' => false, 'error' => $e->getMessage()])
                );
            }
            exit(0);
        }
        $pids[] = $pid;
    }

    $deadline = microtime(true) + 15;
    while (microtime(true) < $deadline) {
        $ready = 0;
        for ($i = 0; $i < $workers; $i++) {
            if (file_exists("{$dir}/ready_{$i}")) {
                $ready++;
            }
        }
        if ($ready === $workers) {
            break;
        }
        usleep(1000);
    }

    touch("{$dir}/go");
    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
    }

    $results = [];
    for ($i = 0; $i < $workers; $i++) {
        $file = "{$dir}/result_{$i}.json";
        $results[$i] = is_file($file)
            ? json_decode((string) file_get_contents($file), true)
            : ['ok' => false, 'error' => 'Tidak ada hasil dari proses anak.'];
    }

    foreach (glob($dir . '/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($dir);

    return $results;
}

function makeFixture(PDO $pdo, int $stock, int $quota): array
{
    $suffix = strtoupper(bin2hex(random_bytes(3)));

    $stmt = $pdo->prepare('INSERT INTO categories (nama, deskripsi) VALUES (?, ?)');
    $stmt->execute(['Tes ' . $suffix, 'Fixture tes konkurensi']);
    $categoryId = (int) $pdo->lastInsertId();

    $stmt = $pdo->prepare(
        'INSERT INTO events (
            kode, nama, category_id, tanggal_mulai, tanggal_label, venue, kota,
            penyelenggara, deskripsi, syarat_ketentuan
         ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        'EVT' . $suffix,
        'Event Tes ' . $suffix,
        $categoryId,
        '2026-12-31',
        '31 Desember 2026',
        'Lokasi Tes',
        'Kota Tes',
        'Penyelenggara Tes',
        'Fixture tes konkurensi',
        'Syarat tes',
    ]);
    $eventId = (int) $pdo->lastInsertId();

    $stmt = $pdo->prepare(
        'INSERT INTO ticket_categories (
            event_id, nama, harga, kuota_awal, stok_sisa, status
         ) VALUES (?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([$eventId, 'Reguler', 100000, $quota, $stock, $stock > 0 ? 'On Sale' : 'Habis']);
    $ticketCategoryId = (int) $pdo->lastInsertId();

    return [
        'category_id'        => $categoryId,
        'event_id'           => $eventId,
        'ticket_category_id' => $ticketCategoryId,
    ];
}

function makePaidOrderFixture(PDO $pdo, array $fixture, int $quantity, string $status = 'Lunas'): array
{
    $suffix = strtoupper(bin2hex(random_bytes(4)));
    $cancelCode = strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));

    $stmt = $pdo->prepare(
        'INSERT INTO orders (
            nomor_invoice, event_id, ticket_category_id, jumlah,
            subtotal, biaya_layanan, total, metode_pembayaran, status, cancel_code,
            pemesan_nama, pemesan_tipe_identitas, pemesan_nomor_identitas, pemesan_email, pemesan_wa
         ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        'INV-TST-' . $suffix,
        $fixture['event_id'],
        $fixture['ticket_category_id'],
        $quantity,
        $quantity * 100000,
        0,
        $quantity * 100000,
        'QRIS',
        $status,
        $cancelCode,
        'Pemesan Tes',
        'KTP',
        '3171010101010001',
        'pemesan.' . strtolower($suffix) . '@example.com',
        '+6281200000001',
    ]);
    $orderId = (int) $pdo->lastInsertId();

    $stmtTicket = $pdo->prepare(
        'INSERT INTO tickets (
            order_id, event_id, ticket_category_id, kode_tiket, nama_pemegang,
            tipe_identitas, nomor_identitas, email, jenis_kelamin, wa
         ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    for ($i = 1; $i <= $quantity; $i++) {
        $stmtTicket->execute([
            $orderId,
            $fixture['event_id'],
            $fixture['ticket_category_id'],
            'TKL-' . strtoupper(bin2hex(random_bytes(3))),
            'Pemegang ' . $i,
            'KTP',
            '317101010101000' . $i,
            'pemegang' . $i . '.' . strtolower($suffix) . '@example.com',
            'Laki-laki',
            '+628120000000' . $i,
        ]);
    }

    $order = $pdo->prepare('SELECT nomor_invoice, event_id, pemesan_nama, pemesan_email FROM orders WHERE id = ?');
    $order->execute([$orderId]);
    $row = $order->fetch();

    return [
        'order_id'     => $orderId,
        'cancel_code'  => $cancelCode,
        'nomor_invoice' => $row['nomor_invoice'],
        'event_id'     => (int) $row['event_id'],
        'pemesan_nama' => $row['pemesan_nama'],
        'pemesan_email' => $row['pemesan_email'],
    ];
}

function getStock(PDO $pdo, int $ticketCategoryId): int
{
    $stmt = $pdo->prepare('SELECT stok_sisa FROM ticket_categories WHERE id = ?');
    $stmt->execute([$ticketCategoryId]);
    return (int) $stmt->fetchColumn();
}

$tests = [];

$tests['pembatalan ganda paralel hanya mengembalikan stok sekali'] = function () use ($cfg): void {
    $pdo = testPdo($cfg);
    $fixture = makeFixture($pdo, 8, 10);
    $order = makePaidOrderFixture($pdo, $fixture, 2);

    $payload = [
        'cancel_code'    => $order['cancel_code'],
        'nomor_invoice'  => $order['nomor_invoice'],
        'pemesan_nama'   => $order['pemesan_nama'],
        'pemesan_email'  => $order['pemesan_email'],
        'event_id'       => $order['event_id'],
        'alasan'         => 'Tes balapan pembatalan',
    ];

    $results = runConcurrent(4, function (int $i) use ($cfg, $payload): array {
        $orderModel = new Order(testPdo($cfg));
        $result = $orderModel->cancelOrder($payload);
        return ['cancellation_ref' => $result['cancellation_ref']];
    });

    // Proses anak yang keluar menutup salinan koneksi PDO milik induk, jadi buka ulang.
    $pdo = testPdo($cfg);

    $success = 0;
    $failed = 0;
    foreach ($results as $result) {
        if (!empty($result['ok'])) {
            $success++;
        } else {
            $failed++;
        }
    }

    check($success === 1, 'tepat satu pembatalan berhasil');
    check($failed === 3, 'tiga permintaan pembatalan lain ditolak');
    check(getStock($pdo, $fixture['ticket_category_id']) === 10, 'stok kembali tepat 10, bukan 12 atau 14');

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM stock_transactions WHERE order_id = ? AND jenis = "IN"');
    $stmt->execute([$order['order_id']]);
    check((int) $stmt->fetchColumn() === 1, 'hanya satu mutasi stok IN untuk pesanan yang dibatalkan');

    $stmt = $pdo->prepare('SELECT status_checkin FROM tickets WHERE order_id = ?');
    $stmt->execute([$order['order_id']]);
    $statuses = $stmt->fetchAll(PDO::FETCH_COLUMN);
    check(count($statuses) === 2 && count(array_filter($statuses, static fn($s) => $s === 'Dibatalkan')) === 2, 'semua tiket ditandai Dibatalkan');
};

$tests['pembayaran paralel dengan token sama hanya membuat satu pesanan'] = function () use ($cfg): void {
    $pdo = testPdo($cfg);
    $fixture = makeFixture($pdo, 5, 5);
    $orderModel = new Order($pdo);
    $token = bin2hex(random_bytes(16));

    $hold = $orderModel->holdStock($fixture['ticket_category_id'], 2, $token, 600);
    check(!empty($hold['ok']), 'hold stok awal berhasil');
    check(getStock($pdo, $fixture['ticket_category_id']) === 3, 'hold memotong stok dari 5 menjadi 3');

    $payload = [
        'ticket_category_id' => $fixture['ticket_category_id'],
        'jumlah'             => 2,
        'metode'             => 'QRIS',
        'checkout_token'     => $token,
        'buyer'              => [
            'nama'             => 'Pemesan Paralel',
            'tipe_identitas'   => 'KTP',
            'nomor_identitas'  => '3171010101010001',
            'email'            => 'pemesan.paralel@example.com',
            'wa'               => '+6281200000001',
        ],
        'attendees'          => [
            [
                'nama'            => 'Pemegang Satu',
                'tipe_identitas'  => 'KTP',
                'nomor_identitas' => '3171010101010001',
                'email'           => 'satu@example.com',
                'jenis_kelamin'   => 'Laki-laki',
                'wa'              => '+6281200000001',
            ],
            [
                'nama'            => 'Pemegang Dua',
                'tipe_identitas'  => 'KTP',
                'nomor_identitas' => '3171010101010002',
                'email'           => 'dua@example.com',
                'jenis_kelamin'   => 'Perempuan',
                'wa'              => '+6281200000002',
            ],
        ],
    ];

    $results = runConcurrent(4, function (int $i) use ($cfg, $payload): array {
        $orderModel = new Order(testPdo($cfg));
        $invoice = $orderModel->createPaidOrder($payload);
        return [
            'order_id' => $invoice['order_id'],
            'invoice'  => $invoice['nomor_invoice'],
            'replay'   => !empty($invoice['idempotent_replay']),
        ];
    });

    // Proses anak menutup salinan koneksi PDO induk, jadi buka ulang sebelum verifikasi.
    $pdo = testPdo($cfg);
    $orderModel = new Order($pdo);

    $orderIds = [];
    $invoices = [];
    $newOrders = 0;
    $replays = 0;
    foreach ($results as $result) {
        check(!empty($result['ok']), 'setiap proses selesai tanpa exception');
        $orderIds[] = $result['result']['order_id'];
        $invoices[] = $result['result']['invoice'];
        if (!empty($result['result']['replay'])) {
            $replays++;
        } else {
            $newOrders++;
        }
    }

    check(count(array_unique($orderIds)) === 1, 'semua respons menunjuk order_id yang sama');
    check(count(array_unique($invoices)) === 1, 'semua respons memakai nomor invoice yang sama');
    check($newOrders === 1 && $replays === 3, 'satu pesanan baru dan tiga replay idempoten');

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM orders WHERE checkout_token = ?');
    $stmt->execute([$token]);
    check((int) $stmt->fetchColumn() === 1, 'hanya satu baris orders untuk checkout_token tersebut');

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM tickets WHERE order_id = ?');
    $stmt->execute([$orderIds[0]]);
    check((int) $stmt->fetchColumn() === 2, 'hanya dua tiket diterbitkan');

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM payments WHERE order_id = ?');
    $stmt->execute([$orderIds[0]]);
    check((int) $stmt->fetchColumn() === 1, 'hanya satu catatan pembayaran');

    check(getStock($pdo, $fixture['ticket_category_id']) === 3, 'stok tidak berkurang dua kali saat replay');

    $stmt = $pdo->prepare('SELECT status_hold, jenis, order_id FROM stock_transactions WHERE checkout_token = ?');
    $stmt->execute([$token]);
    $holdRow = $stmt->fetch();
    check($holdRow && $holdRow['status_hold'] === 'PAID' && $holdRow['jenis'] === 'OUT' && (int) $holdRow['order_id'] === $orderIds[0], 'hold berubah menjadi PAID dan terhubung ke pesanan');

    $receipt = $orderModel->findPaidOrderReceiptByToken($token);
    check(is_array($receipt) && !empty($receipt['idempotent_replay']) && (int) $receipt['order_id'] === $orderIds[0], 'lookup invoice replay mengembalikan pesanan yang sama');
};

$tests['hold kedaluwarsa tidak dapat diperpanjang'] = function () use ($cfg): void {
    $pdo = testPdo($cfg);
    $fixture = makeFixture($pdo, 3, 3);
    $orderModel = new Order($pdo);
    $token = bin2hex(random_bytes(16));

    $hold = $orderModel->holdStock($fixture['ticket_category_id'], 1, $token, 60);
    check(!empty($hold['ok']), 'hold aktif berhasil dibuat');

    $pdo->prepare('UPDATE stock_transactions SET expires_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE checkout_token = ?')
        ->execute([$token]);

    $before = $pdo->prepare('SELECT expires_at FROM stock_transactions WHERE checkout_token = ?');
    $before->execute([$token]);
    $expiresBefore = $before->fetchColumn();

    check($orderModel->extendHoldByToken($token, 600) === false, 'extend mengembalikan false untuk hold kedaluwarsa');

    $after = $pdo->prepare('SELECT expires_at FROM stock_transactions WHERE checkout_token = ?');
    $after->execute([$token]);
    check($after->fetchColumn() === $expiresBefore, 'expires_at hold kedaluwarsa tidak berubah');

    $activeToken = bin2hex(random_bytes(16));
    $activeHold = $orderModel->holdStock($fixture['ticket_category_id'], 1, $activeToken, 60);
    check(!empty($activeHold['ok']), 'hold aktif kedua dibuat');
    check($orderModel->extendHoldByToken($activeToken, 600) === true, 'hold aktif dapat diperpanjang');

    $activeExpires = $pdo->prepare('SELECT expires_at FROM stock_transactions WHERE checkout_token = ?');
    $activeExpires->execute([$activeToken]);
    $newExpires = $activeExpires->fetchColumn();
    check(strtotime((string) $newExpires) > (int) $activeHold['expires_at'], 'expires_at hold aktif bertambah');
};

$tests['perubahan jumlah dan pelepasan hold memakai urutan kunci yang sama'] = function () use ($cfg): void {
    $pdo = testPdo($cfg);
    $fixture = makeFixture($pdo, 5, 5);
    $orderModel = new Order($pdo);
    $token = bin2hex(random_bytes(16));

    $hold = $orderModel->holdStock($fixture['ticket_category_id'], 1, $token, 600);
    check(!empty($hold['ok']) && getStock($pdo, $fixture['ticket_category_id']) === 4, 'hold awal mengurangi stok 5 menjadi 4');

    $increase = $orderModel->updateHoldQuantity($token, 3);
    check(!empty($increase['ok']) && getStock($pdo, $fixture['ticket_category_id']) === 2, 'penambahan jumlah memotong dua stok lagi');

    $decrease = $orderModel->updateHoldQuantity($token, 2);
    check(!empty($decrease['ok']) && getStock($pdo, $fixture['ticket_category_id']) === 3, 'pengurangan jumlah mengembalikan satu stok');

    check($orderModel->releaseHoldByToken($token) === true, 'pelepasan hold berhasil');
    check(getStock($pdo, $fixture['ticket_category_id']) === 5, 'stok kembali 5 setelah hold dilepas');
    check($orderModel->releaseHoldByToken($token) === false, 'pelepasan kedua mengembalikan false');
    check(getStock($pdo, $fixture['ticket_category_id']) === 5, 'stok tidak berubah pada pelepasan kedua');
};

$tests['pelepasan hold kedaluwarsa global mengembalikan stok dan menandai RELEASED'] = function () use ($cfg): void {
    $pdo = testPdo($cfg);
    $fixture = makeFixture($pdo, 2, 2);
    $orderModel = new Order($pdo);
    $token = bin2hex(random_bytes(16));

    $hold = $orderModel->holdStock($fixture['ticket_category_id'], 1, $token, 60);
    check(!empty($hold['ok']) && getStock($pdo, $fixture['ticket_category_id']) === 1, 'hold mengurangi stok menjadi 1');

    $pdo->prepare('UPDATE stock_transactions SET expires_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE checkout_token = ?')
        ->execute([$token]);

    $released = $orderModel->releaseExpiredHolds();
    check($released >= 1, 'minimal satu hold kedaluwarsa dilepas');
    check(getStock($pdo, $fixture['ticket_category_id']) === 2, 'stok kembali 2 setelah pelepasan global');

    $stmt = $pdo->prepare('SELECT status_hold FROM stock_transactions WHERE checkout_token = ?');
    $stmt->execute([$token]);
    check($stmt->fetchColumn() === 'RELEASED', 'status hold menjadi RELEASED');
};

$tests['pembayaran tanpa hold aktif ditolak untuk token yang diberikan'] = function () use ($cfg): void {
    $pdo = testPdo($cfg);
    $fixture = makeFixture($pdo, 5, 5);
    $orderModel = new Order($pdo);
    $token = bin2hex(random_bytes(16));

    $rejected = false;
    try {
        $orderModel->createPaidOrder([
            'ticket_category_id' => $fixture['ticket_category_id'],
            'jumlah'             => 1,
            'metode'             => 'QRIS',
            'checkout_token'     => $token,
            'buyer'              => [
                'nama'            => 'Tanpa Hold',
                'tipe_identitas'  => 'KTP',
                'nomor_identitas' => '3171010101010001',
                'email'           => 'tanpa.hold@example.com',
                'wa'              => '+6281200000001',
            ],
            'attendees'          => [[
                'nama'            => 'Tanpa Hold',
                'tipe_identitas'  => 'KTP',
                'nomor_identitas' => '3171010101010001',
                'email'           => 'tanpa.hold@example.com',
                'jenis_kelamin'   => 'Laki-laki',
                'wa'              => '+6281200000001',
            ]],
        ]);
    } catch (RuntimeException $e) {
        $rejected = str_contains($e->getMessage(), 'hold');
    }

    check($rejected, 'token tanpa hold aktif ditolak dan stok tidak berubah');
    check(getStock($pdo, $fixture['ticket_category_id']) === 5, 'stok tetap 5');
};

$failed = 0;
foreach ($tests as $name => $test) {
    echo PHP_EOL . '== ' . $name . ' ==' . PHP_EOL;
    try {
        $test();
    } catch (Throwable $e) {
        $failed++;
        echo 'FAIL: ' . $e->getMessage() . PHP_EOL;
    }
}

echo PHP_EOL . ($failed === 0 ? 'Semua tes lulus.' : "{$failed} tes gagal.") . PHP_EOL;
exit($failed === 0 ? 0 : 1);
