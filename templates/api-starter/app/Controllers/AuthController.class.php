<?php
namespace App\Controllers;

use App\DataStores\UserDataStore;
use App\Lib\JwtSecret;
use Taphra\Auth;
use Taphra\Auth\UnusablePasswordException;
use Taphra\RateLimiter;
use Taphra\Validator;

class AuthController extends AppController
{
    // POST /api/auth/register  {"name", "email", "password"}
    public function register(): string
    {
        JwtSecret::get();   // no account is created while no token can be issued
        $data = $this->input();
        $v = Validator::make($data, [
            'name'     => 'required|string|min:2|max:100',
            'email'    => 'required|string|email|max:255',
            'password' => 'required|string|min:8|max:200',
        ]);
        if ($v->validate()->fails()) {
            return $this->apiError(422, 'Validation failed', ['errors' => $v->errors()]);
        }

        // Argon2id where PHP has it, else bcrypt. A password the algorithm
        // cannot take whole (a NUL byte, or over 72 bytes with bcrypt) is a
        // validation error, not a password that is quietly cut.
        try {
            $hash = Auth::hashPassword((string) $data['password']);
        } catch (UnusablePasswordException $e) {
            return $this->apiError(422, 'Validation failed', ['errors' => ['password' => [$e->getMessage()]]]);
        }

        $email = strtolower(trim((string) $data['email']));
        if ((new UserDataStore())->exists(['email' => $email])) {
            return $this->apiError(409, 'This email is already registered.');
        }

        $user = UserDataStore::create([
            'name'     => (string) $data['name'],
            'email'    => $email,
            'password' => $hash,
        ]);

        return $this->created(
            ['user' => UserDataStore::publicFields($user), 'token' => $this->issueToken($user->toArray())],
            '/api/auth/me'
        );
    }

    // POST /api/auth/login  {"email", "password"}
    public function login(): string
    {
        JwtSecret::get();
        $data  = $this->input();
        // Anything but text (a JSON number, list or object) counts as empty.
        $email    = is_string($data['email'] ?? null) ? strtolower(trim($data['email'])) : '';
        $password = is_string($data['password'] ?? null) ? $data['password'] : '';

        // 5 attempts per address and client IP (a successful login starts the
        // count again), then a 15 minute wait. attempt() counts and checks in
        // one step: parallel requests cannot all pass before one is counted.
        $limiter = RateLimiter::using(RateLimiter::cacher(), 'login', 5, 900);
        $key     = hash('sha256', $email . '|' . ($_SERVER['REMOTE_ADDR'] ?? ''));
        if (!$limiter->attempt($key)) {
            $this->header('Retry-After', (string) max(1, $limiter->availableIn($key)));
            return $this->apiError(429, 'Too many failed logins. Try again later.');
        }

        // An unknown email is checked against a dummy hash (Auth::verifyPassword()
        // with null), so the answer takes as long as for a real account.
        $user = $email !== '' ? UserDataStore::firstWhere(['email' => $email]) : null;
        if (!Auth::verifyPassword($password, $user === null ? null : (string) $user['password']) || $user === null) {
            return $this->apiError(401, 'Wrong email or password.');
        }
        $limiter->clear($key);

        // A hash made with an older algorithm or cost (bcrypt before Argon2id
        // was available) is upgraded now, while the password is at hand.
        if (Auth::needsRehash((string) $user['password'])) {
            try {
                $user->password = Auth::hashPassword($password);
                $user->save();
            } catch (UnusablePasswordException) {
                // Keep the old hash: the password cannot be hashed again as it is.
            }
        }

        return $this->json(['user' => UserDataStore::publicFields($user), 'token' => $this->issueToken($user->toArray())]);
    }

    // GET /api/auth/me  (Bearer token)
    public function me(): string
    {
        $claims = $this->requireUser();
        $user   = UserDataStore::findById((int) $claims['sub']);
        if ($user === null) {
            return $this->apiError(401, 'The token is invalid or has expired.');
        }
        return $this->json(['user' => UserDataStore::publicFields($user)]);
    }
}
