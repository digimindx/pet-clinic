<?php
declare(strict_types=1);

namespace Clinic\Repositories;

use Clinic\Core\Db;
use Clinic\Core\Settings;

/**
 * جرس التنبيهات.
 *
 * مفيش جدول «تنبيهات»: العناصر بتتحسب من البيانات نفسها كل مرة (مواعيد النهاردة، متابعات مستحقة/متأخرة،
 * حسابات لسه مغيّرتش كلمة المرور). اللي بيتخزن هو «اللي اتقرأ» بس، في notification_reads.
 *
 * المفتاح (key) مش ثابت عن قصد: فيه بصمة للمحتوى (md5 للعدد وأقدم تاريخ أو للـ ids). يعني لما يتغير الوضع —
 * تطعيم جديد يستحق، أو موعد جديد النهاردة — المفتاح بيتغير فالتنبيه يرجع «جديد» من نفسه، ومافيش حالة قديمة
 * بتخلي الجرس ساكت عن حاجة جديدة.
 */
final class Notifications
{
    public function __construct(private Db $db)
    {
    }

    /**
     * @return list<array{key:string,severity:string,title:string,detail:string,url:string}>
     */
    public function items(int $clinicId, string $tz, bool $canFollowUps, bool $canAppointments, bool $canUsers): array
    {
        $items = [];
        $today = (new \DateTimeImmutable('today', new \DateTimeZone($tz)))->format('Y-m-d');

        if ($canAppointments) {
            $count = (int)$this->db->value(
                'SELECT COUNT(*) FROM appointments WHERE clinic_id = ? AND status = ? AND starts_at >= ? AND starts_at < ?',
                [$clinicId, 'booked', $today . ' 00:00:00', (new \DateTimeImmutable($today, new \DateTimeZone($tz)))->modify('+1 day')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')]
            );
            if ($count > 0) {
                $items[] = [
                    'key' => 'ap-today:' . md5($today . '|' . $count),
                    'severity' => 'info',
                    'title' => 'مواعيد النهاردة',
                    'detail' => ar_count($count, 'موعد واحد لسه محجوز', 'موعدين لسه محجوزين', 'مواعيد لسه محجوزة', 'موعد لسه محجوز'),
                    'url' => '/appointments',
                ];
            }
        }

        if ($canFollowUps) {
            $days = (int)(new Settings($this->db))->get($clinicId, 'vaccination_due_days', '7');
            $days = ($days >= 1 && $days <= 30) ? $days : 7;
            $cutoff = (new \DateTimeImmutable($today))->modify('+' . $days . ' days')->format('Y-m-d');
            foreach ([['overdue', 'متأخر', $today], ['soon', 'قريب', $cutoff]] as [$code, $label, $until]) {
                $row = $this->db->one(
                    'SELECT COUNT(*) AS n, MIN(v.next_due_on) AS oldest FROM vaccinations v'
                    . ' JOIN patients p ON p.clinic_id = v.clinic_id AND p.id = v.patient_id'
                    . ' JOIN owners o ON o.clinic_id = p.clinic_id AND o.id = p.owner_id'
                    . ' WHERE v.clinic_id = ? AND v.next_due_on IS NOT NULL AND p.deleted_at IS NULL'
                    . ' AND p.deceased_on IS NULL AND o.deleted_at IS NULL AND o.status = ' . "'active'" . ' AND ' . ($code === 'overdue' ? 'v.next_due_on < ?' : 'v.next_due_on >= ? AND v.next_due_on <= ?'),
                    $code === 'overdue' ? [$clinicId, $today] : [$clinicId, $today, $until]
                );
                $n = (int)($row['n'] ?? 0);
                if ($n > 0) {
                    $items[] = [
                        'key' => 'fu-' . $code . ':' . md5($n . '|' . (string)($row['oldest'] ?? '')),
                        'severity' => $code === 'overdue' ? 'err' : 'warn',
                        'title' => $code === 'overdue' ? 'تطعيمات متأخرة' : 'تطعيمات مستحقة قريب',
                        'detail' => ar_count($n, 'حيوان واحد', 'حيوانين', 'حيوانات', 'حيوان')
                            . ($code === 'overdue' ? ' · أقدمها ' . (string)($row['oldest'] ?? '') : ' · خلال ' . ar_count($days, 'يوم واحد', 'يومين', 'أيام', 'يوم')),
                        'url' => '/follow-ups/vaccinations?filter=' . $code,
                    ];
                }
            }
        }

        if ($canUsers) {
            $count = (int)$this->db->value(
                'SELECT COUNT(*) FROM users WHERE clinic_id = ? AND deleted_at IS NULL AND active = 1 AND must_change_password = 1',
                [$clinicId]
            );
            if ($count > 0) {
                $items[] = [
                    'key' => 'usr-pwd:' . md5((string)$count),
                    'severity' => 'warn',
                    'title' => 'حسابات لم تغيّر كلمة المرور',
                    'detail' => ar_count($count, 'حساب واحد', 'حسابين', 'حسابات', 'حساب') . ' لازم تغيّرها عند أول دخول',
                    'url' => '/settings/users',
                ];
            }
        }

        return $items;
    }

    /** @return list<string> the keys this user has already seen */
    public function readKeys(int $clinicId, int $userId): array
    {
        $rows = $this->db->all('SELECT notif_key FROM notification_reads WHERE clinic_id = ? AND user_id = ?', [$clinicId, $userId]);
        return array_map(static fn (array $r): string => (string)$r['notif_key'], $rows);
    }

    /**
     * Marks exactly these keys as read and forgets the ones that no longer exist, so the table stays one row
     * per live notification instead of growing forever.
     * @param list<string> $keys
     */
    public function markRead(int $clinicId, int $userId, array $keys): void
    {
        $keys = array_values(array_unique(array_slice(array_filter($keys, static fn ($k): bool => is_string($k) && $k !== ''), 0, 50)));
        $this->db->transaction(function (Db $db) use ($clinicId, $userId, $keys): void {
            $db->run('DELETE FROM notification_reads WHERE clinic_id = ? AND user_id = ?', [$clinicId, $userId]);
            foreach ($keys as $key) {
                $db->insert('notification_reads', [
                    'clinic_id' => $clinicId,
                    'user_id' => $userId,
                    'notif_key' => $key,
                    'read_at' => \Clinic\Core\Clock::ts(),
                ]);
            }
        });
    }
}
