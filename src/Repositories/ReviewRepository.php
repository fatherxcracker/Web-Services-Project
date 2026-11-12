<?php
declare(strict_types=1);

namespace App\Repositories;

use Closure;
use PDO;

class ReviewRepository {

    private ?PDO $pdo = null;

    public function __construct(private Closure $connect)
    {
    }


    // Select reviews with movie title 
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


    //WHERE clause for one movie's reviews
    private function buildWhere(int $movieId, array $filters): array {

        $whereClauses = ['r.movie_id = :movieId'];
        $queryParams = ['movieId' => $movieId];

        //filter by rating if provided
        if (isset($filters['minRating'])) {
            $whereClauses[] = 'r.rating >= :minRating';
            $queryParams['minRating'] = (int) $filters['minRating'];
        }

        //filter by userId if provided
        if (isset($filters['userId'])) {
            $whereClauses[] = 'r.user_id = :userId';
            $queryParams['userId'] = (int) $filters['userId'];
        }

        return ['WHERE ' . implode(' AND ', $whereClauses), $queryParams];

    }


    //total count of reviews for a movie
    public function countByMovieId(int $movieId, array $filters): int {

        [$whereSql, $queryParams] = $this->buildWhere($movieId, $filters);

        $stmt = $this->db()->prepare('SELECT COUNT(*) FROM reviews r ' . $whereSql);
        $stmt->execute($queryParams);

        return (int) $stmt->fetchColumn();

    }

    //page of reviews for a movie
    public function findByMovieId(int $movieId, array $filters, int $limit, int $offset): array {
        //build WHERE clause and query params
        [$whereSql, $queryParams] = $this->buildWhere($movieId, $filters);
    
        //sql with WHERE clause, ORDER BY, LIMIT and OFFSET
        $sql = self::SELECT . ' ' . $whereSql . ' ORDER BY r.review_id LIMIT :limit OFFSET :offset';
        $stmt = $this->db()->prepare($sql);

        //bind filter params
        foreach ($queryParams as $key => $val) {
            $stmt->bindValue(":$key", $val);
        }

        //bind pagination params as integers
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);

        $stmt->execute();

        return array_map([$this, 'toPublic'], $stmt->fetchAll());
    

    }


    //newest reviews of a movie first (used by GET /v1/movies/{id}/details)
    public function findLatestByMovieId(int $movieId, int $limit): array {

        $stmt = $this->db()->prepare(self::SELECT . ' WHERE r.movie_id = :movieId ORDER BY r.review_id DESC LIMIT :limit');
        $stmt->bindValue(':movieId', $movieId, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return array_map([$this, 'toPublic'], $stmt->fetchAll());

    }


    //check if movie exists
    public function movieExists(int $movieId): bool {

        $stmt = $this->db()->prepare('SELECT 1 FROM movies WHERE movie_id = :id');
        $stmt->execute(['id' => $movieId]);
        return (bool) $stmt->fetchColumn();

    }


    //check if user exists
    public function userExists(int $userId): bool  {

        $stmt = $this->db()->prepare('SELECT 1 FROM users WHERE user_id = :id');
        $stmt->execute(['id' => $userId]);
        return (bool) $stmt->fetchColumn();

    }

    // has this user already reviewed this movie? (one review per user per movie)
    public function userHasReviewed(int $userId, int $movieId): bool
    {
        $stmt = $this->db()->prepare('SELECT 1 FROM reviews WHERE user_id = :userId AND movie_id = :movieId');
        $stmt->execute(['userId' => $userId, 'movieId' => $movieId]);
        return (bool) $stmt->fetchColumn();
    }




    //find review by id
    public function findById(int $id): ?array {

        $stmt = $this->db()->prepare(self::SELECT . ' WHERE r.review_id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();

        return $row ? $this->toPublic($row) : null;
    }

    //insert new review
    public function create(int $movieId, int $userId, int $rating, string $body): int {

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


    //update rating and body of a review
    public function update(int $id, int $rating, string $body): void {

        $stmt = $this->db()->prepare(
            'UPDATE reviews SET rating = :rating, body = :body WHERE review_id = :id'
        );

        $stmt->execute([
            'rating' => $rating,
            'body'   => $body,
            'id'     => $id,
        ]);

    }

    //delete a review
    public function delete(int $id): void {

        $stmt = $this->db()->prepare('DELETE FROM reviews WHERE review_id = :id');
        $stmt->execute(['id' => $id]);

    }


    

}