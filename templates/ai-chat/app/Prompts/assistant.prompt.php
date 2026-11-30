<?php

use Taphra\Ai\Prompt;

/**
 * The assistant's instructions (system) and the shape of each user turn.
 */
return new class extends Prompt {
    /** The system message every new conversation starts with (ChatController::conversation() reads it). */
    public function system(): string
    {
        return 'You are a helpful, friendly assistant. Be concise but thorough. '
             . 'If you are unsure about something, say so rather than guessing.';
    }

    /**
     * The user turn template: the message as typed, filled in through
     * with(['message' => ...]). The chat adds user messages itself, so only
     * code that calls toMessages() with a message uses it.
     */
    public function user(): string
    {
        return '{message}';
    }
};
