<?php
declare(strict_types=1);

namespace App\External;

use PDO;
use Throwable;

// Imports TMDB titles into our movies table (used by bin/tmdb-import.php).
//
// Rules:
//   - a title is matched on (tmdb_id, type): TMDB numbers movies and series separately,
//     so movie 1396 and series 1396 are different titles
//   - new titles are inserted; titles we already have are NEVER overwritten,
//     only their empty fields (poster, synopsis, genre, year, runtime) are filled in
//   - TMDB's lists don't include runtimes, so imported titles start without one;
//     refreshExisting() fetches each title's details to fill them in
//   - every value is cut to the size of its column and goes in as an SQL parameter
//   - each page is one transaction, so a failure never leaves half a page behind
final class TmdbImporter
{
    private const MAX_TITLE = 255;
    private const MAX_SYNOPSIS = 500;
    private const MAX_GENRE = 100;
    private const MIN_YEAR = 1870;
    private const MAX_YEAR = 2100;
    private const PAUSE_MICROSECONDS = 100_000; // small pause between TMDB calls, to stay polite

    public function __construct(private PDO $db, private TmdbClient $tmdb, private string $requestId)
    {
    }

    // import $pages pages of a TMDB list for one type ('movie' or 'series')
    // $out receives one progress line at a time; returns counts
    public function importList(string $type, string $list, int $pages, callable $out): array
    {
        $counts = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0, 'failed' => 0];

        $genres = $this->tmdb->fetchGenres($type, $this->requestId);
        if ($genres['status'] !== 'ok') {
            $out("{$type}: could not load genres ({$genres['reason']}), skipping");
            $counts['failed']++;
            return $counts;
        }

        $lastPage = $pages;
        for ($page = 1; $page <= $lastPage; $page++) {
            $result = $this->tmdb->fetchList($type, $list, $page, $genres['data'], $this->requestId);
            if ($result['status'] !== 'ok') {
                $out("{$type} {$list} page {$page}: TMDB unavailable ({$result['reason']}), stopping {$type}");
                $counts['failed']++;
                break;
            }

            // don't ask for pages TMDB says don't exist
            $lastPage = min($pages, $result['data']['totalPages']);

            $pageCounts = $this->savePage($result['data']['items'], $type);
            foreach ($pageCounts as $key => $n) {
                $counts[$key] += $n;
            }
            $out(sprintf(
                '%s %s page %d: %d titles (%d new, %d updated, %d unchanged)',
                $type, $list, $page, array_sum($pageCounts),
                $pageCounts['inserted'], $pageCounts['updated'], $pageCounts['unchanged']
            ));

            usleep(self::PAUSE_MICROSECONDS);
        }

        return $counts;
    }

    // for titles that have a tmdb_id but are missing a poster or a runtime
    // (e.g. the seed movies, or anything imported from a list), fetch their details
    // and fill in the empty fields. One TMDB request per title.
    public function refreshExisting(callable $out): array
    {
        $counts = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0, 'failed' => 0];

        $rows = $this->db->query(
            'SELECT movie_id, tmdb_id, type, title FROM movies
             WHERE tmdb_id IS NOT NULL AND (poster_url IS NULL OR runtime_minutes IS NULL)
             ORDER BY movie_id LIMIT 1000'
        )->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $row) {
            $result = $this->tmdb->fetchDetails((int) $row['tmdb_id'], (string) $row['type'], $this->requestId);
            if ($result['status'] !== 'ok') {
                $out("#{$row['movie_id']} {$row['title']}: TMDB unavailable ({$result['reason']})");
                $counts['failed']++;
                continue;
            }

            $d = $result['data'];
            $changed = $this->fillEmpty((int) $row['movie_id'], [
                'posterUrl' => $d['posterUrl'],
                'synopsis'  => $d['overview'],
                'genre'     => $d['genres'][0] ?? null,
                'year'      => $this->year($d['releaseDate']),
                'runtime'   => $d['runtimeMinutes'],
            ]);
            $counts[$changed ? 'updated' : 'unchanged']++;
            $out("#{$row['movie_id']} {$row['title']}: " . ($changed ? 'filled in' : 'nothing to fill'));

            usleep(self::PAUSE_MICROSECONDS);
        }

        return $counts;
    }

    // insert or fill in one page of titles, in one transaction
    private function savePage(array $items, string $type): array
    {
        $counts = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0];

        $this->db->beginTransaction();
        try {
            $find = $this->db->prepare('SELECT movie_id FROM movies WHERE tmdb_id = :tmdbId AND type = :type LIMIT 1');
            $insert = $this->db->prepare(
                'INSERT INTO movies (tmdb_id, type, title, release_year, runtime_minutes, genre, synopsis, poster_url)
                 VALUES (:tmdbId, :type, :title, :year, NULL, :genre, :synopsis, :posterUrl)'
            );

            foreach ($items as $item) {
                $values = [
                    'posterUrl' => $item['posterUrl'],
                    'synopsis'  => $this->cut($item['overview'], self::MAX_SYNOPSIS),
                    'genre'     => $this->cut($item['genre'], self::MAX_GENRE),
                    'year'      => $this->year($item['releaseDate']),
                    'runtime'   => null, // not in TMDB's lists; --refresh fills it in
                ];

                $find->execute(['tmdbId' => $item['tmdbId'], 'type' => $type]);
                $existingId = $find->fetchColumn();

                if ($existingId !== false) {
                    $counts[$this->fillEmpty((int) $existingId, $values) ? 'updated' : 'unchanged']++;
                    continue;
                }

                unset($values['runtime']); // the INSERT has runtime_minutes = NULL already
                $insert->execute($values + [
                    'tmdbId' => $item['tmdbId'],
                    'type'   => $type,
                    'title'  => $this->cut($item['title'], self::MAX_TITLE),
                ]);
                $counts['inserted']++;
            }

            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        return $counts;
    }

    // only fills columns that are still NULL; returns true if anything changed
    private function fillEmpty(int $movieId, array $values): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE movies SET
                poster_url   = COALESCE(poster_url, :posterUrl),
                synopsis     = COALESCE(synopsis, :synopsis),
                genre        = COALESCE(genre, :genre),
                release_year = COALESCE(release_year, :year),
                runtime_minutes = COALESCE(runtime_minutes, :runtime)
             WHERE movie_id = :id'
        );
        $stmt->execute([
            'posterUrl' => $values['posterUrl'],
            'synopsis'  => $this->cut($values['synopsis'], self::MAX_SYNOPSIS),
            'genre'     => $this->cut($values['genre'], self::MAX_GENRE),
            'year'      => $values['year'],
            'runtime'   => $values['runtime'],
            'id'        => $movieId,
        ]);
        return $stmt->rowCount() > 0;
    }

    // "1977-05-25" -> 1977 (null if missing or out of range)
    private function year(?string $date): ?int
    {
        if ($date === null) {
            return null;
        }
        $year = (int) substr($date, 0, 4);
        return $year >= self::MIN_YEAR && $year <= self::MAX_YEAR ? $year : null;
    }

    private function cut(?string $text, int $max): ?string
    {
        if ($text === null || trim($text) === '') {
            return null;
        }
        $text = trim($text);
        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1) . '…' : $text;
    }
}
