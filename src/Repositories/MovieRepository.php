<?php
declare(strict_types=1);

namespace App\Repositories;

use Closure;
use PDO;


class MovieRepository
{
    private ?PDO $pdo = null;

    public function __construct(private Closure $connect)
    {
    }

    private const SELECT = <<<SQL
        SELECT m.movie_id, m.type, m.title, m.release_year, m.runtime_minutes,
               m.genre, m.synopsis, m.poster_url,
               ROUND(AVG(r.rating), 1) AS average_rating,
               COUNT(r.review_id)      AS review_count
        FROM movies m
        LEFT JOIN reviews r ON r.movie_id = m.movie_id
        SQL;

    public function findAll(): array
    {
        $stmt = $this->db()->query(self::SELECT . ' GROUP BY m.movie_id ORDER BY m.movie_id');
        return array_map([$this, 'toPublic'], $stmt->fetchAll());
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->db()->prepare(self::SELECT . ' WHERE m.movie_id = :id GROUP BY m.movie_id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        return $row ? $this->toPublic($row) : null;
    }

    private function db(): PDO
    {
        return $this->pdo ??= ($this->connect)();
    }

    private function toPublic(array $row): array
    {
        return [
            'id'             => (int) $row['movie_id'],
            'type'           => $row['type'],
            'title'          => $row['title'],
            'releaseYear'    => $row['release_year'] !== null ? (int) $row['release_year'] : null,
            'runtimeMinutes' => $row['runtime_minutes'] !== null ? (int) $row['runtime_minutes'] : null,
            'genre'          => $row['genre'],
            'synopsis'       => $row['synopsis'],
            'posterUrl'      => $row['poster_url'],
            'averageRating'  => $row['average_rating'] !== null ? (float) $row['average_rating'] : null,
            'reviewCount'    => (int) $row['review_count'],
        ];
    }
}
