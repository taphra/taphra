<?php
namespace App\Controllers;

use App\Lib\ChatPassword;
use Taphra\Ai\AI;
use Taphra\Ai\Conversation;
use Taphra\Ai\Prompt;
use Taphra\Config;
use Taphra\RateLimiter;
use Taphra\Request;
use Taphra\Session;

/**
 * The chat page and its endpoints.
 *
 *   GET  /             the chat, or the sign-in form
 *   POST /login        password from CHAT_PASSWORD
 *   POST /logout
 *   POST /chat/stream  one message; the reply streams back as Server-Sent Events
 *   POST /chat/send    one message; the reply as JSON
 *   POST /chat/clear   forget the conversation
 *
 * Every POST needs the CSRF token, and the chat endpoints a signed-in
 * session. Each message counts against a per-IP hourly limit.
 */
class ChatController extends AppController
{
    private const SIGNED_IN = 'chat_signed_in';

    /**
     * Runs before every action: the parent checks the CSRF token on each POST
     * (autoVerifyCsrf in AppController), then the session starts, because
     * the sign-in flag and the conversation key live in it.
     */
    public function beforeAction()
    {
        parent::beforeAction();
        Session::start();
    }

    // GET /
    public function index(): void
    {
        $this->viewTitle = Config::get('app.app_name');
        $this->closed    = ChatPassword::get() === null;
        $this->signedIn  = $this->signedIn();
        $this->failed    = isset($_GET['failed']);
        $this->messages  = $this->signedIn
            ? array_values(array_filter($this->conversation()->getMessages(), fn($m) => $m['role'] !== 'system'))
            : [];
        $this->autoRender = true;
    }

    // POST /login
    public function login(): void
    {
        // 5 attempts per client IP (signing in starts the count again), then
        // a 15 minute wait. attempt() counts and checks in one step: parallel
        // requests cannot all pass before one is counted.
        $limiter = RateLimiter::using(RateLimiter::cacher(), 'chat-login', 5, 900);
        $ip      = Request::clientIP();
        if (!$limiter->attempt($ip) || !ChatPassword::matches((string) ($_POST['password'] ?? ''))) {
            $this->redirect('/?failed=1');
        }
        $limiter->clear($ip);
        Session::regenerateId();
        Session::set(self::SIGNED_IN, true);
        $this->redirect('/');
    }

    // POST /logout
    public function logout(): void
    {
        $this->conversation()->clear();
        Session::destroy();
        $this->redirect('/');
    }

    // POST /chat/stream  message=...
    public function stream(): string
    {
        $refused = $this->refuse();
        if ($refused !== null) {
            return $refused;
        }
        $conversation = $this->conversation();
        $conversation->addUserMessage($this->message());

        $this->sse((function () use ($conversation) {
            $reply = '';
            try {
                foreach (AI::provider()->stream($conversation->getMessages()) as $chunk) {
                    $reply .= $chunk;
                    yield json_encode(['chunk' => $chunk], JSON_UNESCAPED_UNICODE);
                }
            } catch (\Throwable $e) {
                $this->log('AI provider: ' . $e->getMessage(), \Taphra\Logger::TYPE_ERROR);
                yield json_encode(['error' => 'The AI provider did not answer. Try again in a moment.']);
            }
            if ($reply !== '') {
                $conversation->addAssistantMessage($reply);
            }
        })());
    }

    // POST /chat/send  message=...  (no streaming)
    public function send(): string
    {
        $refused = $this->refuse();
        if ($refused !== null) {
            return $refused;
        }
        $conversation = $this->conversation();
        $conversation->addUserMessage($this->message());
        try {
            $reply = (string) (AI::provider()->complete($conversation->getMessages())['content'] ?? '');
        } catch (\Throwable $e) {
            $this->log('AI provider: ' . $e->getMessage(), \Taphra\Logger::TYPE_ERROR);
            return $this->json(['error' => 'The AI provider did not answer. Try again in a moment.'], 502);
        }
        $conversation->addAssistantMessage($reply);
        return $this->json(['reply' => $reply]);
    }

    // POST /chat/clear
    public function clear(): string
    {
        if (!$this->signedIn()) {
            return $this->json(['error' => 'Sign in first.'], 401);
        }
        $this->conversation()->clear();
        return $this->json(['ok' => true]);
    }

    /** A JSON error response when this message may not go to the AI, else null. */
    private function refuse(): ?string
    {
        if (!$this->signedIn()) {
            return $this->json(['error' => 'Sign in first.'], 401);
        }
        $message = $this->message();
        $max     = (int) Config::get('app.chat.max_message_chars', 4000);
        if ($message === '' || mb_strlen($message) > $max) {
            return $this->json(['error' => "Write a message of 1 to $max characters."], 422);
        }
        // Counted and checked in one step (attempt()), so parallel messages
        // cannot all pass before one is counted.
        $limiter = RateLimiter::using(RateLimiter::cacher(), 'chat-messages', (int) Config::get('app.chat.messages_per_hour', 30), 3600);
        $ip      = Request::clientIP();
        if (!$limiter->attempt($ip)) {
            header('Retry-After: ' . max(1, $limiter->availableIn($ip)));
            return $this->json(['error' => 'Too many messages. Try again later.'], 429);
        }
        return null;
    }

    /** Whether this session signed in with the password; always false while the chat is closed (no CHAT_PASSWORD). */
    private function signedIn(): bool
    {
        return ChatPassword::get() !== null && Session::get(self::SIGNED_IN) === true;
    }

    /** The posted "message" field, trimmed ('' when missing). */
    private function message(): string
    {
        return trim((string) ($_POST['message'] ?? ''));
    }

    /**
     * This session's conversation, with the system prompt from
     * app/Prompts/assistant.prompt.php. It is kept in the cache (an hour
     * after the last message) under a hash of the session id, not in the
     * session itself: sse() closes the session while the reply streams, so
     * the reply could not be saved there.
     */
    private function conversation(): Conversation
    {
        $conversation = AI::conversation('chat-' . hash('sha256', Session::sessionId()), 'cache');
        if ($conversation->count() === 0) {
            $conversation->addSystemMessage(Prompt::load('assistant')->toMessages()[0]['content']);
        }
        return $conversation;
    }
}
