<?php
declare(strict_types=1);

namespace App\Repositories;

use Closure;
use PDO;

class ReviewRepository
{
    private ?PDO $pdo = null;

    public function __construct(private Closure $connect)
    {
    }

    // Review rows with the title of the movie they belong to
    private const SELECT = <<<SQL
        SELECT r.review_id, r.movie_id, r.user_id, r.rating, r.body,
               m.title AS movie_title
        FROM reviews r
        JOIN movies m ON m.movie_id = r.movie_id
        SQL;

    private function db(): PDO
    {
        return $this->pdo ??= ($this->connect)();
    }

    // Map database columns to the public JSON field names
    private function toPublic(array $row): array
    {
        return [
            'id'         => (int) $row['review_id'],
            'movieId'    => (int) $row['movie_id'],
            'userId'     => (int) $row['user_id'],
            'rating'     => (int) $row['rating'],
            'body'       => $row['body'],
        ];
    }

    // WHERE clause for one movie's reviews.
    // Supported filters: minRating, userId (both bound as parameters)
    private function buildWhere(int $movieId, array $filters): array
    {
        $whereClauses = ['r.movie_id = :movieId'];
        $queryParams = ['movieId' => $movieId];

        if (isset($filters['minRating'])) {
            $whereClauses[] = 'r.rating >= :minRating';
            $queryParams['minRating'] = (int) $filters['minRating'];
        }

        if (isset($filters['userId'])) {
            $whereClauses[] = 'r.user_id = :userId';
            $queryParams['userId'] = (int) $filters['userId'];
        }

        return ['WHERE ' . implode(' AND ', $whereClauses), $queryParams];
    }

    // Total number of reviews of a movie that match the filters (for pagination metadata)
    public function countByMovieId(int $movieId, array $filters): int
    {
        [$whereSql, $queryParams] = $this->buildWhere($movieId, $filters);

        $stmt = $this->db()->prepare('SELECT COUNT(*) FROM reviews r ' . $whereSql);
        $stmt->execute($queryParams);

        return (int) $stmt->fetchColumn();
    }

    // One page of a movie's reviews, oldest first
    public function findByMovieId(int $movieId, array $filters, int $limit, int $offset): array
    {
        [$whereSql, $queryParams] = $this->buildWhere($movieId, $filters);

        $sql = self::SELECT . ' ' . $whereSql . ' ORDER BY r.review_id LIMIT :limit OFFSET :offset';
        $stmt = $this->db()->prepare($sql);

        foreach ($queryParams as $key => $val) {
            $stmt->bindValue(":$key", $val);
        }

        // LIMIT and OFFSET must be bound as integers
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);

        $stmt->execute();

        return array_map([$this, 'toPublic'], $stmt->fetchAll());
    }

    // Newest reviews of a movie first (used by GET /v1/movies/{id}/details)
    public function findLatestByMovieId(int $movieId, int $limit): array
    {
        $stmt = $this->db()->prepare(self::SELECT . ' WHERE r.movie_id = :movieId ORDER BY r.review_id DESC LIMIT :limit');
        $stmt->bindValue(':movieId', $movieId, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return array_map([$this, 'toPublic'], $stmt->fetchAll());
    }

    public function movieExists(int $movieId): bool
    {
        $stmt = $this->db()->prepare('SELECT 1 FROM movies WHERE movie_id = :id');
        $stmt->execute(['id' => $movieId]);
        return (bool) $stmt->fetchColumn();
    }

    public function userExists(int $userId): bool
    {
        $stmt = $this->db()->prepare('SELECT 1 FROM users WHERE user_id = :id');
        $stmt->execute(['id' => $userId]);
        return (bool) $stmt->fetchColumn();
    }

    // Has this user already reviewed this movie? (one review per user per movie)
    public function userHasReviewed(int $userId, int $movieId): bool
    {
        $stmt = $this->db()->prepare('SELECT 1 FROM reviews WHERE user_id = :userId AND movie_id = :movieId');
        $stmt->execute(['userId' => $userId, 'movieId' => $movieId]);
        return (bool) $stmt->fetchColumn();
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->db()->prepare(self::SELECT . ' WHERE r.review_id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();

        return $row ? $this->toPublic($row) : null;
    }

    // Insert a review and return its new id
    public function create(int $movieId, int $userId, int $rating, string $body): int
    {
        $stmt = $this->db()->prepare(
            'INSERT INTO reviews (movie_id, user_id, rating, body)
             VALUES (:movieId, :userId, :rating, :body)'
        );

        $stmt->execute([
            'movieId' => $movieId,
            'userId'  => $userId,
            'rating'  => $rating,
            'body'    => $body,
        ]);

        return (int) $this->db()->lastInsertId();
    }

    // Change the rating and text of a review
    public function update(int $id, int $rating, string $body): void
    {
        $stmt = $this->db()->prepare(
            'UPDATE reviews SET rating = :rating, body = :body WHERE review_id = :id'
        );

        $stmt->execute([
            'rating' => $rating,
            'body'   => $body,
            'id'     => $id,
        ]);
    }

    public function delete(int $id): void
    {
        $stmt = $this->db()->prepare('DELETE FROM reviews WHERE review_id = :id');
        $stmt->execute(['id' => $id]);
    }
}
