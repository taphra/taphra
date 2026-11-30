<?php
namespace App\Lib;

/**
 * The secret that signs the API's tokens: the JWT_SECRET environment
 * variable (or the line in .env, which app/bootstrap.php reads). It has no
 * default: without a secret of at least 32 bytes no token is issued or
 * accepted.
 */
final class JwtSecret
{
    public const MIN_BYTES = 32;

    /**
     * @throws \RuntimeException when JWT_SECRET is missing or shorter than 32 bytes
     */
    public static function get(): string
    {
        $secret = getenv('JWT_SECRET');
        if (!is_string($secret) || strlen($secret) < self::MIN_BYTES) {
            throw new \RuntimeException(
                'JWT_SECRET must be set to a random value of at least ' . self::MIN_BYTES . ' bytes, in the environment or in .env. '
                . 'Generate one with: php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"'
            );
        }
        return $secret;
    }

    /**
     * Composer post-create-project-cmd: append a new random JWT_SECRET to
     * .env unless it has one.
     */
    public static function writeToEnv($event = null): void
    {
        $env     = getcwd() . DIRECTORY_SEPARATOR . '.env';
        $content = is_file($env) ? (string) file_get_contents($env) : '';
        if (preg_match('/^JWT_SECRET=/m', $content) === 1) {
            return;
        }
        if ($content !== '' && !str_ends_with($content, "\n")) {
            $content .= "\n";
        }
        file_put_contents($env, $content . 'JWT_SECRET=' . bin2hex(random_bytes(32)) . "\n");
        @chmod($env, 0600);
        if ($event !== null && method_exists($event, 'getIO')) {
            $event->getIO()->write('  <info>✓</info> JWT_SECRET written to .env');
        }
    }
}
