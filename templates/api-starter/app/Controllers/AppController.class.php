<?php
namespace App\Controllers;

use App\Lib\JwtSecret;
use Taphra\Auth\Jwt;
use Taphra\Exceptions\UnauthorizedException;
use Taphra\RestController;

/**
 * Base class for the API's controllers: JSON helpers from RestController,
 * plus the request body and the signed-in user.
 *
 * Clients authenticate with "Authorization: Bearer <token>" (no cookies), so
 * there is no CSRF token to send.
 */
class AppController extends RestController
{
    /** The JSON (or form) body of the request. */
    protected function input(): array
    {
        return is_array($_POST) ? $_POST : [];
    }

    /**
     * The token's claims (sub = user id), or a 401 when the request has no
     * valid, unexpired access token (a refresh token is refused).
     *
     * @throws UnauthorizedException
     */
    protected function requireUser(): array
    {
        $header = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if (!preg_match('/^Bearer\s+(\S+)$/i', $header, $m)) {
            throw new UnauthorizedException('Send "Authorization: Bearer <token>" from /api/auth/login.');
        }
        $secret = JwtSecret::get();
        try {
            $claims = Jwt::decode($m[1], $secret);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            throw new UnauthorizedException('The token is invalid or has expired.');
        }
        if (!isset($claims['sub']) || !Jwt::isAccessToken($claims)) {
            throw new UnauthorizedException('The token is invalid or has expired.');
        }
        return $claims;
    }

    /** A signed access token for a user, valid for one hour. */
    protected function issueToken(array $user): string
    {
        return Jwt::encode(['sub' => (int) $user['id'], Jwt::USE_CLAIM => Jwt::ACCESS], JwtSecret::get(), 3600);
    }
}
