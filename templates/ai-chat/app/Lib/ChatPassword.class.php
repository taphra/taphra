<?php
namespace App\Lib;

/**
 * The password that opens the chat: CHAT_PASSWORD in the environment or in
 * .env (which app/bootstrap.php reads). Without one of at least 12
 * characters the chat stays closed.
 */
final class ChatPassword
{
    public const MIN_LENGTH = 12;

    /** The configured password, or null when the chat is closed. */
    public static function get(): ?string
    {
        $password = getenv('CHAT_PASSWORD');
        return is_string($password) && strlen($password) >= self::MIN_LENGTH ? $password : null;
    }

    /**
     * Whether $given is the configured password, compared in constant time
     * (hash_equals). Always false while the chat is closed.
     */
    public static function matches(string $given): bool
    {
        $password = self::get();
        return $password !== null && hash_equals($password, $given);
    }

    /**
     * Composer post-create-project-cmd: append a random CHAT_PASSWORD to
     * .env unless it has one.
     */
    public static function writeToEnv($event = null): void
    {
        $env     = getcwd() . DIRECTORY_SEPARATOR . '.env';
        $content = is_file($env) ? (string) file_get_contents($env) : '';
        if (preg_match('/^CHAT_PASSWORD=/m', $content) === 1) {
            return;
        }
        if ($content !== '' && !str_ends_with($content, "\n")) {
            $content .= "\n";
        }
        file_put_contents($env, $content . 'CHAT_PASSWORD=' . bin2hex(random_bytes(12)) . "\n");
        @chmod($env, 0600);
        if ($event !== null && method_exists($event, 'getIO')) {
            $event->getIO()->write('  <info>✓</info> CHAT_PASSWORD written to .env (the password that opens the chat)');
        }
    }
}
