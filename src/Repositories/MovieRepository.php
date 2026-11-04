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

    // sort allowlist: the ONLY column expressions that can appear in ORDER BY.
    // the client's ?sort= value is used as a key here and never put into the SQL itself
    public const SORT_COLUMNS = [
        'id'     => 'm.movie_id',
        'title'  => 'm.title',
        'year'   => 'm.release_year',
        'rating' => 'AVG(r.rating)',
    ];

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

    // one page of movies matching the filters, in the requested order
    // $sort must be a key of SORT_COLUMNS and $order 'asc' or 'desc' (checked again here, not just in the controller)
    public function findPage(array $filters, string $sort, string $order, int $limit, int $offset): array
    {
        [$whereSql, $params] = $this->buildWhere($filters);

        $sql = self::SELECT . ' ' . $whereSql
            . ' GROUP BY m.movie_id ' . $this->orderBy($sort, $order)
            . ' LIMIT :limit OFFSET :offset';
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

    // the movie's TMDB id (null if the movie doesn't exist or was never linked to TMDB)
    // kept out of the public movie shape; only the details endpoint needs it
    public function findTmdbId(int $id): ?int
    {
        $stmt = $this->db()->prepare('SELECT tmdb_id FROM movies WHERE movie_id = :id');
        $stmt->execute(['id' => $id]);
        $tmdbId = $stmt->fetchColumn();

        return $tmdbId === false || $tmdbId === null ? null : (int) $tmdbId;
    }

    // insert a new movie; $movie holds validated values (see MovieController::validateMovie)
    // returns the new movie_id
    public function create(array $movie): int
    {
        $stmt = $this->db()->prepare(
            'INSERT INTO movies (type, title, release_year, runtime_minutes, genre, synopsis, poster_url)
             VALUES (:type, :title, :releaseYear, :runtimeMinutes, :genre, :synopsis, :posterUrl)'
        );
        $stmt->execute($this->movieParams($movie));

        return (int) $this->db()->lastInsertId();
    }

    // replace every editable field of a movie (PUT); the id, tmdb_id and reviews are not touched
    public function update(int $id, array $movie): void
    {
        $stmt = $this->db()->prepare(
            'UPDATE movies
             SET type = :type, title = :title, release_year = :releaseYear, runtime_minutes = :runtimeMinutes,
                 genre = :genre, synopsis = :synopsis, poster_url = :posterUrl
             WHERE movie_id = :id'
        );
        $stmt->execute($this->movieParams($movie) + ['id' => $id]);
    }

    // delete a movie together with its reviews and watchlist entries
    // (the foreign keys would block deleting the movie on its own).
    // one transaction: either all three deletes happen, or none of them do
    // returns false if there was no movie with this id
    public function delete(int $id): bool
    {
        $db = $this->db();
        $db->beginTransaction();

        try {
            $db->prepare('DELETE FROM watchlist_items WHERE movie_id = :id')->execute(['id' => $id]);
            $db->prepare('DELETE FROM reviews WHERE movie_id = :id')->execute(['id' => $id]);

            $stmt = $db->prepare('DELETE FROM movies WHERE movie_id = :id');
            $stmt->execute(['id' => $id]);
            $deleted = $stmt->rowCount() > 0;

            $db->commit();
            return $deleted;
        } catch (\Throwable $e) {
            // undo the partial deletes, then let the ErrorHandler return a clean 500
            $db->rollBack();
            throw $e;
        }
    }

    // the same 7 parameters for INSERT and UPDATE
    private function movieParams(array $movie): array
    {
        return [
            'type'           => $movie['type'],
            'title'          => $movie['title'],
            'releaseYear'    => $movie['releaseYear'],
            'runtimeMinutes' => $movie['runtimeMinutes'],
            'genre'          => $movie['genre'],
            'synopsis'       => $movie['synopsis'],
            'posterUrl'      => $movie['posterUrl'],
        ];
    }

    // ORDER BY built only from allowlisted pieces:
    //   - movies with no value (e.g. no reviews yet = no rating) always go last
    //   - movie_id is always added as a tie-breaker, so equal values keep a fixed order
    //     and no movie is shown twice or skipped between pages
    private function orderBy(string $sort, string $order): string
    {
        $column = self::SORT_COLUMNS[$sort] ?? self::SORT_COLUMNS['id'];
        $direction = $order === 'desc' ? 'DESC' : 'ASC';

        if ($sort === 'id') {
            return "ORDER BY m.movie_id {$direction}";
        }

        return "ORDER BY {$column} IS NULL, {$column} {$direction}, m.movie_id ASC";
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
