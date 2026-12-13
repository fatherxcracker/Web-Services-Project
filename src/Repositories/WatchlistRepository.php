<?php
declare(strict_types=1);

namespace App\Repositories;

use Closure;
use PDO;

class WatchlistRepository
{
    private ?PDO $pdo = null;

    public function __construct(private Closure $connect)
    {
    }

    // Watchlist rows with the movie details
    private const SELECT = <<<SQL
        SELECT w.user_id, w.movie_id, w.status,
               m.title, m.type, m.genre, m.release_year
        FROM watchlist_items w
        JOIN movies m ON m.movie_id = w.movie_id
        SQL;

    private function db(): PDO
    {
        return $this->pdo ??= ($this->connect)();
    }

    // Map database columns to the public JSON field names
    private function toPublic(array $row): array
    {
        return [
            'userId'      => (int) $row['user_id'],
            'movieId'     => (int) $row['movie_id'],
            'title'       => $row['title'],
            'type'        => $row['type'],
            'genre'       => $row['genre'],
            'releaseYear' => $row['release_year'] !== null ? (int) $row['release_year'] : null,
            'status'      => $row['status'],
        ];
    }

    // WHERE clause for one user's watchlist.
    // Supported filters: status, genre, type (all exact matches, all bound)
    private function buildWhere(int $userId, array $filters): array
    {
        $whereClauses = ['w.user_id = :userId'];
        $queryParams = ['userId' => $userId];

        if (isset($filters['status'])) {
            $whereClauses[] = 'w.status = :status';
            $queryParams['status'] = $filters['status'];
        }

        if (isset($filters['genre'])) {
            $whereClauses[] = 'm.genre = :genre';
            $queryParams['genre'] = $filters['genre'];
        }

        if (isset($filters['type'])) {
            $whereClauses[] = 'm.type = :type';
            $queryParams['type'] = $filters['type'];
        }

        return ['WHERE ' . implode(' AND ', $whereClauses), $queryParams];
    }

    // Total matching items (for the pagination metadata).
    // The JOIN is needed because genre and type live on the movies table.
    public function countByUserId(int $userId, array $filters): int
    {
        [$whereSql, $queryParams] = $this->buildWhere($userId, $filters);

        $stmt = $this->db()->prepare(
            'SELECT COUNT(*) FROM watchlist_items w JOIN movies m ON m.movie_id = w.movie_id ' . $whereSql
        );
        $stmt->execute($queryParams);

        return (int) $stmt->fetchColumn();
    }

    // One page of a user's watchlist
    public function findByUserId(int $userId, array $filters, int $limit, int $offset): array
    {
        [$whereSql, $queryParams] = $this->buildWhere($userId, $filters);

        $sql = self::SELECT . ' ' . $whereSql . ' ORDER BY w.movie_id LIMIT :limit OFFSET :offset';
        $stmt = $this->db()->prepare($sql);

        // Bind filter params: integers as integers, text as text
        foreach ($queryParams as $key => $val) {
            $stmt->bindValue(':' . $key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }

        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return array_map([$this, 'toPublic'], $stmt->fetchAll());
    }

    // One watchlist item (null if that movie is not on that user's list)
    public function findItem(int $userId, int $movieId): ?array
    {
        $stmt = $this->db()->prepare(self::SELECT . ' WHERE w.user_id = :userId AND w.movie_id = :movieId');
        $stmt->execute(['userId' => $userId, 'movieId' => $movieId]);
        $row = $stmt->fetch();

        return $row ? $this->toPublic($row) : null;
    }

    public function userExists(int $userId): bool
    {
        $stmt = $this->db()->prepare('SELECT 1 FROM users WHERE user_id = :id');
        $stmt->execute(['id' => $userId]);
        return (bool) $stmt->fetchColumn();
    }

    public function movieExists(int $movieId): bool
    {
        $stmt = $this->db()->prepare('SELECT 1 FROM movies WHERE movie_id = :id');
        $stmt->execute(['id' => $movieId]);
        return (bool) $stmt->fetchColumn();
    }

    // Add a movie to a user's watchlist
    public function add(int $userId, int $movieId, string $status): void
    {
        $stmt = $this->db()->prepare(
            'INSERT INTO watchlist_items (user_id, movie_id, status)
             VALUES (:userId, :movieId, :status)'
        );
        $stmt->execute(['userId' => $userId, 'movieId' => $movieId, 'status' => $status]);
    }

    // Change the status of an item
    public function updateStatus(int $userId, int $movieId, string $status): void
    {
        $stmt = $this->db()->prepare(
            'UPDATE watchlist_items SET status = :status
             WHERE user_id = :userId AND movie_id = :movieId'
        );
        $stmt->execute(['status' => $status, 'userId' => $userId, 'movieId' => $movieId]);
    }

    // Remove a movie from a user's watchlist
    public function remove(int $userId, int $movieId): void
    {
        $stmt = $this->db()->prepare(
            'DELETE FROM watchlist_items WHERE user_id = :userId AND movie_id = :movieId'
        );
        $stmt->execute(['userId' => $userId, 'movieId' => $movieId]);
    }
}
