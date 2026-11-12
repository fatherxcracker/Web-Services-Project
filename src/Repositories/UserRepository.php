<?php
declare(strict_types=1);

namespace App\Repositories;

use Closure;
use PDO;

// all SQL for the users table (Build 3: accounts and login)
class UserRepository
{
    private ?PDO $pdo = null;

    public function __construct(private Closure $connect)
    {
    }

    private function db(): PDO
    {
        return $this->pdo ??= ($this->connect)();
    }

    // the user as the API shows it: never the password hash
    public static function toPublic(array $row): array
    {
        return [
            'id'       => (int) $row['user_id'],
            'username' => $row['username'],
            'email'    => $row['email'],
            'role'     => $row['role'],
            'level'    => (int) $row['level'],
        ];
    }

    // full row including password_hash: only for checking a password, never for a response
    public function findByEmail(string $email): ?array
    {
        $stmt = $this->db()->prepare(
            'SELECT user_id, username, email, password_hash, level, role FROM users WHERE email = :email'
        );
        $stmt->execute(['email' => $email]);
        return $stmt->fetch() ?: null;
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->db()->prepare(
            'SELECT user_id, username, email, level, role FROM users WHERE user_id = :id'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        return $row ? self::toPublic($row) : null;
    }

    public function emailExists(string $email): bool
    {
        $stmt = $this->db()->prepare('SELECT 1 FROM users WHERE email = :email');
        $stmt->execute(['email' => $email]);
        return (bool) $stmt->fetchColumn();
    }

    public function usernameExists(string $username): bool
    {
        $stmt = $this->db()->prepare('SELECT 1 FROM users WHERE username = :username');
        $stmt->execute(['username' => $username]);
        return (bool) $stmt->fetchColumn();
    }

    // new accounts are always role 'user', level 1: roles are only changed in the database
    public function create(string $username, string $email, string $passwordHash): int
    {
        $stmt = $this->db()->prepare(
            'INSERT INTO users (username, email, password_hash, level, role)
             VALUES (:username, :email, :passwordHash, 1, \'user\')'
        );
        $stmt->execute(['username' => $username, 'email' => $email, 'passwordHash' => $passwordHash]);
        return (int) $this->db()->lastInsertId();
    }

    // used when PHP's default hashing settings change (password_needs_rehash)
    public function updatePasswordHash(int $id, string $passwordHash): void
    {
        $stmt = $this->db()->prepare('UPDATE users SET password_hash = :passwordHash WHERE user_id = :id');
        $stmt->execute(['passwordHash' => $passwordHash, 'id' => $id]);
    }
}
