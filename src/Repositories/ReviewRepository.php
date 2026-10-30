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
        SELECT r.review_id, r.movie_id, r.user_id, r.rating, r.body, r.created_at,
               m.title AS movie_title
        FROM reviews r
        JOIN movies m ON m.movie_id = r.movie_id
        SQL;

    //find all reviews
    public function findAll(): array {
        $stmt = $this->db()->query(self::SELECT . ' ORDER BY r.review_id');
        return array_map([$this, 'toPublic'], $stmt->fetchAll());
    }


    //find by id
    public function findById(int $id): ?array {
        $stmt = $this->db()->prepare(self::SELECT . ' WHERE r.review_id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        return $row ? $this->toPublic($row) : null;
    }


    //
    

}