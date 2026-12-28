<?php
declare(strict_types=1);

/**
 * Idempotensi transaksi. Kunci (request_id) ditulis DI DALAM transaksi yang sama dengan posting stok:
 *  - posting gagal/rollback  -> kunci ikut hilang, klien boleh mengulang dengan request_id yang sama;
 *  - posting sukses          -> permintaan ulang mengembalikan respons tersimpan, saldo TIDAK berubah lagi;
 *  - request_id sama + isi berbeda -> 409.
 * Dua permintaan bersamaan: yang kedua menunggu di unique index, lalu melihat hasil yang sudah commit.
 */
final class Idempotency
{
    private static function canonical($v)
    {
        if (is_array($v)) {
            ksort($v);
            return array_map([self::class, 'canonical'], $v);
        }
        return $v;
    }

    /**
     * @param callable $fn  melakukan posting; mengembalikan array body respons
     * @return array{status:int,body:array,replay:bool}
     */
    public static function run(string $requestId, string $endpoint, array $payload, string $actorType, int $actorId, callable $fn, int $okStatus = 201): array
    {
        if (!preg_match('/^[A-Za-z0-9._:-]{8,64}$/', $requestId)) {
            throw new StockException('request_id wajib diisi (8–64 karakter: huruf, angka, titik, titik dua, "-" atau "_").', 422);
        }
        $hash = hash('sha256', (string)json_encode(self::canonical($payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $pdo = Database::pdo();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            try {
                Database::execute('INSERT INTO idempotency_keys (request_id, endpoint, request_hash, actor_type, actor_id) VALUES (?,?,?,?,?)',
                    [$requestId, $endpoint, $hash, $actorType, $actorId]);
            } catch (PDOException $e) {
                if ((string)$e->getCode() !== '23000') {
                    throw $e;
                }
                if ($own) {
                    $pdo->rollBack();
                }
                return self::replay($requestId, $hash);
            }
            $body = $fn();
            Database::execute('UPDATE idempotency_keys SET state = \'DONE\', http_status = ?, response_body = ? WHERE request_id = ?',
                [$okStatus, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $requestId]);
            if ($own) {
                $pdo->commit();
            }
            return ['status' => $okStatus, 'body' => $body, 'replay' => false];
        } catch (Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof StockException && $e->notification) {
                $n = $e->notification;   // ditulis setelah rollback agar tidak ikut hilang
                Notifier::create($n['type'], $n['severity'], $n['title'], $n['message'], $n['ref_type'] ?? null, $n['ref_id'] ?? null, $n['dedupe'] ?? null);
            }
            throw $e;
        }
    }

    private static function replay(string $requestId, string $hash): array
    {
        $row = Database::fetchOne('SELECT request_hash, state, http_status, response_body FROM idempotency_keys WHERE request_id = ?', [$requestId]);
        if (!$row) {
            throw new StockException('Permintaan bentrok. Coba lagi.', 409);
        }
        if (!hash_equals((string)$row['request_hash'], $hash)) {
            throw new StockException('request_id ini sudah dipakai untuk permintaan yang berbeda.', 409);
        }
        if ($row['state'] !== 'DONE') {
            throw new StockException('Permintaan dengan request_id ini sedang diproses.', 409);
        }
        $body = json_decode((string)$row['response_body'], true) ?: [];
        $body['idempotent_replay'] = true;
        return ['status' => 200, 'body' => $body, 'replay' => true];
    }
}
