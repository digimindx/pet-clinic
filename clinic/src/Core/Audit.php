<?php
declare(strict_types=1);

namespace Clinic\Core;

use Throwable;

/**
 * Append-only audit_log writer (the app's DB user has INSERT and SELECT on that table, nothing else).
 * An audit failure is logged and never breaks the user's action.
 */
final class Audit
{
    public function __construct(private Db $db, private Logger $log)
    {
    }

    /** @param array<string,mixed> $details never put passwords or tokens here */
    public function log(int $clinicId, ?int $userId, string $action, ?string $entity = null, ?int $entityId = null, array $details = [], string $ip = ''): void
    {
        try {
            $this->db->insert('audit_log', [
                'clinic_id' => $clinicId,
                'user_id' => $userId,
                'action' => str_cut($action, 60),
                'entity' => $entity,
                'entity_id' => $entityId,
                'ip' => $ip !== '' ? substr($ip, 0, 45) : null,
                'details' => $details === [] ? null : json_encode($details, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                'created_at' => Clock::ts(),
                'created_by' => $userId,
            ]);
        } catch (Throwable $e) {
            $this->log->error('audit write failed: ' . $action, ['class' => get_class($e)]);
        }
    }
}
