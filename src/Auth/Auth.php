<?php
declare(strict_types=1);

namespace App\Auth;

use App\Errors\ApiException;
use Psr\Http\Message\ServerRequestInterface as Request;

// authorization rules from docs/SECURITY_PLAN.md (sections 1 to 3)
// Controllers call these at the top of a protected action:
//   401 = nobody is logged in (or the token is bad)      -> "who are you?"
//   403 = logged in, but this user may not do this       -> "you're not allowed"
// Roles: guest < user < curator (role 'user' and level >= 3) < admin (role 'admin')
final class Auth
{
    // the logged-in user set by AuthMiddleware, or null for a guest
    public static function user(Request $request): ?array
    {
        return $request->getAttribute('user');
    }

    public static function isAdmin(array $user): bool
    {
        return $user['role'] === 'admin';
    }

    public static function isCurator(array $user): bool
    {
        return self::isAdmin($user) || $user['level'] >= 3;
    }

    // any logged-in user, otherwise 401
    public static function requireUser(Request $request): array
    {
        $user = self::user($request);
        if ($user === null) {
            throw ApiException::unauthorized($request->getAttribute('authError') ?? 'Login required');
        }
        return $user;
    }

    // add and edit movies: curators and admins
    public static function requireCurator(Request $request): array
    {
        $user = self::requireUser($request);
        if (!self::isCurator($user)) {
            throw ApiException::forbidden('Only curators (level 3) and admins can add or edit movies');
        }
        return $user;
    }

    // delete movies: admins only
    public static function requireAdmin(Request $request): array
    {
        $user = self::requireUser($request);
        if (!self::isAdmin($user)) {
            throw ApiException::forbidden('Only admins can do this');
        }
        return $user;
    }

    // the owner of a resource; with $adminAllowed an admin may act on it too (moderation)
    public static function requireOwner(Request $request, int $ownerId, bool $adminAllowed, string $what): array
    {
        $user = self::requireUser($request);
        if ($user['id'] !== $ownerId && !($adminAllowed && self::isAdmin($user))) {
            throw ApiException::forbidden("You can only change your own $what");
        }
        return $user;
    }

    // whose watchlist a request is about:
    // /v1/me/watchlist...          -> the logged-in user
    // /v1/users/{userId}/watchlist -> {userId}, which must be the logged-in user
    //                                 (an admin may read any watchlist, but not change it)
    public static function watchlistOwner(Request $request, array $args, bool $adminMayRead): int
    {
        $user = self::requireUser($request);
        $userId = isset($args['userId']) ? (int) $args['userId'] : $user['id'];

        if ($userId !== $user['id'] && !($adminMayRead && self::isAdmin($user))) {
            throw ApiException::forbidden('A watchlist is private: you can only use your own');
        }
        return $userId;
    }
}
