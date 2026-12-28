<?php
declare(strict_types=1);

final class Audit
{
    /** Kunci yang tidak boleh pernah dicatat. */
    private const SECRET_KEYS = ['password', 'pass', 'pwd', 'token', 'secret', 'hash', 'csrf'];

    private static function scrub($data)
    {
        if (!is_array($data)) {
            return $data;
        }
        foreach ($data as $k => $v) {
            $lk = strtolower((string)$k);
            foreach (self::SECRET_KEYS as $s) {
                if (str_contains($lk, $s)) {
                    $data[$k] = '[disembunyikan]';
                    continue 2;
                }
            }
            if (is_array($v)) {
                $data[$k] = self::scrub($v);
            }
        }
        return $data;
    }

    /**
     * @param array|null $actor ['type'=>'ADMIN|API|SYSTEM','id'=>int|null,'label'=>string]; default: admin pada sesi.
     */
    public static function log(string $action, ?string $entityType = null, ?int $entityId = null,
                               ?string $description = null, $old = null, $new = null, ?array $actor = null): void
    {
        if ($actor === null) {
            if (!empty($_SESSION['admin_id'])) {
                $actor = ['type' => 'ADMIN', 'id' => (int)$_SESSION['admin_id'], 'label' => (string)($_SESSION['admin_email'] ?? '')];
            } else {
                $actor = ['type' => 'SYSTEM', 'id' => null, 'label' => null];
            }
        }
        $enc = function ($v) {
            return $v === null ? null : json_encode(self::scrub($v), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        };
        Database::execute(
            'INSERT INTO audit_logs (actor_type, actor_id, actor_label, action, entity_type, entity_id, description, old_values, new_values, ip_address)
             VALUES (?,?,?,?,?,?,?,?,?,?)',
            [
                $actor['type'], $actor['id'] ?? null, isset($actor['label']) ? mb_substr((string)$actor['label'], 0, 120) : null,
                mb_substr($action, 0, 60), $entityType, $entityId,
                $description !== null ? mb_substr($description, 0, 500) : null,
                $enc($old), $enc($new), client_ip(),
            ]
        );
    }
}
