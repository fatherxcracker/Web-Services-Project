<?php
declare(strict_types=1);

namespace App\Repositories;

use Closure;
use PDO;

// failed logins (login_attempts table), used to slow down password guessing (SECURITY_PLAN.md section 4)
// Times use the database clock (NOW()), like api_tokens, so PHP and MariaDB can't disagree.
class LoginAttemptRepository
{
    private ?PDO $pdo = null;

    public function __construct(private Closure $connect)
    {
    }

    private function db(): PDO
    {
        return $this->pdo ??= ($this->connect)();
    }

    public function record(string $email, string $ip): void
    {
        $stmt = $this->db()->prepare('INSERT INTO login_attempts (email, ip) VALUES (:email, :ip)');
        $stmt->execute(['email' => mb_substr($email, 0, 255), 'ip' => substr($ip, 0, 45)]);
    }

    // How many seconds until this email or IP may try again, or 0 if it isn't blocked.
    // Blocked = at least $limit failures within the last $windowSeconds. It unblocks when the
    // oldest of those $limit failures leaves the window.
    public function secondsBlocked(string $column, string $value, int $limit, int $windowSeconds): int
    {
        $column = $column === 'ip' ? 'ip' : 'email';   // column names can't be bound: allowlist

        $stmt = $this->db()->prepare(
            "SELECT TIMESTAMPDIFF(SECOND, NOW(), attempted_at + INTERVAL :window1 SECOND)
             FROM login_attempts
             WHERE $column = :value AND attempted_at > NOW() - INTERVAL :window2 SECOND
             ORDER BY attempted_at DESC, id DESC
             LIMIT 1 OFFSET :skip"
        );
        $stmt->bindValue(':window1', $windowSeconds, PDO::PARAM_INT);
        $stmt->bindValue(':window2', $windowSeconds, PDO::PARAM_INT);
        $stmt->bindValue(':value', $value);
        $stmt->bindValue(':skip', $limit - 1, PDO::PARAM_INT);   // the $limit-th most recent failure
        $stmt->execute();

        $seconds = $stmt->fetchColumn();
        return $seconds === false ? 0 : max(1, (int) $seconds);
    }

    // a successful login wipes that email's failures, so a typo earlier doesn't count against you
    public function clearEmail(string $email): void
    {
        $stmt = $this->db()->prepare('DELETE FROM login_attempts WHERE email = :email');
        $stmt->execute(['email' => mb_substr($email, 0, 255)]);
    }

    // housekeeping: old rows are never needed again
    public function deleteOld(): void
    {
        $this->db()->exec('DELETE FROM login_attempts WHERE attempted_at < NOW() - INTERVAL 1 DAY');
    }
}
