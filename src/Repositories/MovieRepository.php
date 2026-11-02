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

    // total number of movies matching the filters (for the metadata)
    public function count(array $filters): int
    {
        [$whereSql, $params] = $this->buildWhere($filters);

        $stmt = $this->db()->prepare('SELECT COUNT(*) FROM movies m ' . $whereSql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    // one page of movies matching the filters, ordered by id (unique, so pages never overlap)
    public function findPage(array $filters, int $limit, int $offset): array
    {
        [$whereSql, $params] = $this->buildWhere($filters);

        $sql = self::SELECT . ' ' . $whereSql
            . ' GROUP BY m.movie_id ORDER BY m.movie_id LIMIT :limit OFFSET :offset';
        $stmt = $this->db()->prepare($sql);

        foreach ($params as $key => $value) {
            $stmt->bindValue(":$key", $value);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return array_map([$this, 'toPublic'], $stmt->fetchAll());
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->db()->prepare(self::SELECT . ' WHERE m.movie_id = :id GROUP BY m.movie_id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        return $row ? $this->toPublic($row) : null;
    }

    // WHERE clause from the (already validated) filters
    // every value goes in as a :parameter, never pasted into the SQL
    private function buildWhere(array $filters): array
    {
        $clauses = [];
        $params = [];

        if (isset($filters['type'])) {
            $clauses[] = 'm.type = :type';
            $params['type'] = $filters['type'];
        }

        if (isset($filters['genre'])) {
            $clauses[] = 'LOWER(m.genre) = LOWER(:genre)';
            $params['genre'] = $filters['genre'];
        }

        // title search: escape % and _ so they are matched literally
        if (isset($filters['q'])) {
            $clauses[] = 'm.title LIKE :q';
            $params['q'] = '%' . addcslashes($filters['q'], '\\%_') . '%';
        }

        if (isset($filters['yearFrom'])) {
            $clauses[] = 'm.release_year >= :yearFrom';
            $params['yearFrom'] = $filters['yearFrom'];
        }

        if (isset($filters['yearTo'])) {
            $clauses[] = 'm.release_year <= :yearTo';
            $params['yearTo'] = $filters['yearTo'];
        }

        $whereSql = $clauses ? 'WHERE ' . implode(' AND ', $clauses) : '';
        return [$whereSql, $params];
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
