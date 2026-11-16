<?php
declare(strict_types=1);

namespace App\Repositories;

use Closure;
use PDO;

// login tokens (api_tokens table, SECURITY_PLAN.md section 4)
// - the client gets a random 64-character token once, at login
// - the database only ever stores its SHA-256 hash, so a stolen table can't be used to log in
// - expiry uses the database clock (NOW()), so PHP and MariaDB can't disagree about time zones
class TokenRepository
{
    public const LIFETIME_HOURS = 24;     // default; TOKEN_LIFETIME_HOURS in config.local.php changes it
    private const MAX_LIFETIME_HOURS = 720; // 30 days

    // hours a new token stays valid: TOKEN_LIFETIME_HOURS (1 to 720) if set, otherwise 24
    public static function lifetimeHours(): int
    {
        $hours = defined('TOKEN_LIFETIME_HOURS') ? (int) constant('TOKEN_LIFETIME_HOURS') : self::LIFETIME_HOURS;
        return max(1, min(self::MAX_LIFETIME_HOURS, $hours));
    }

    private ?PDO $pdo = null;

    public function __construct(private Closure $connect)
    {
    }

    private function db(): PDO
    {
        return $this->pdo ??= ($this->connect)();
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    // a valid token is exactly 64 hex characters (32 random bytes)
    public static function looksValid(string $token): bool
    {
        return preg_match('/^[a-f0-9]{64}$/', $token) === 1;
    }

    // creates a token for the user; returns [token, expiresAt as ISO 8601 UTC, e.g. 2026-11-17T20:54:00Z]
    public function issue(int $userId): array
    {
        $token = bin2hex(random_bytes(32));

        $stmt = $this->db()->prepare(
            'INSERT INTO api_tokens (token_hash, user_id, expires_at)
             VALUES (:tokenHash, :userId, NOW() + INTERVAL ' . self::lifetimeHours() . ' HOUR)'
        );
        $stmt->execute(['tokenHash' => self::hash($token), 'userId' => $userId]);

        // UNIX_TIMESTAMP reads expires_at in the database's own time zone, so the ISO 8601 UTC
        // value below is correct whatever time zone PHP or MariaDB is set to
        $stmt = $this->db()->prepare('SELECT UNIX_TIMESTAMP(expires_at) FROM api_tokens WHERE token_hash = :tokenHash');
        $stmt->execute(['tokenHash' => self::hash($token)]);

        return [$token, gmdate('Y-m-d\TH:i:s\Z', (int) $stmt->fetchColumn())];
    }

    // the user behind a token, or null if the token is unknown or expired
    public function findUser(string $token): ?array
    {
        if (!self::looksValid($token)) {
            return null;
        }

        $stmt = $this->db()->prepare(
            'SELECT u.user_id, u.username, u.email, u.level, u.role
             FROM api_tokens t
             JOIN users u ON u.user_id = t.user_id
             WHERE t.token_hash = :tokenHash AND t.expires_at > NOW()'
        );
        $stmt->execute(['tokenHash' => self::hash($token)]);
        $row = $stmt->fetch();

        return $row ? UserRepository::toPublic($row) : null;
    }

    // logout: the token stops working immediately
    public function revoke(string $token): void
    {
        $stmt = $this->db()->prepare('DELETE FROM api_tokens WHERE token_hash = :tokenHash');
        $stmt->execute(['tokenHash' => self::hash($token)]);
    }

    // housekeeping, run at each login so the table doesn't grow forever
    public function deleteExpired(): void
    {
        $this->db()->exec('DELETE FROM api_tokens WHERE expires_at <= NOW()');
    }
}
