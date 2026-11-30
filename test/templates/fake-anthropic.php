<?php
/**
 * A local stand-in for the Anthropic Messages API (POST /v1/messages), for
 * the template checks and the tutorial proofs. No network, no key.
 *
 *   php -S 127.0.0.1:PORT test/templates/fake-anthropic.php
 *
 * Point a provider at it with base_url: http://127.0.0.1:PORT/v1.
 *
 * It checks requests the way the real API does where a client is most likely
 * to get it wrong (x-api-key and anthropic-version headers, model,
 * max_tokens, alternating roles starting with a user turn, no trailing
 * assistant prefill, tool_result ids that match the tool_use ids of the turn
 * before, no sampling parameters on current models) and answers 400 or 401
 * with the API's error shape otherwise.
 *
 * Answers are deterministic:
 *   - no tools in the request, or tool results already given: a text reply,
 *     "You said: <last user text>", or, after tool results,
 *     "<tool name> returned <result>" for each result;
 *   - tools in the request and no tool result yet: one tool_use block per
 *     tool, with an input built from the tool's schema (a string property
 *     gets the text in double quotes from the user's message, or its last
 *     word; an integer gets 1).
 * With "stream": true the reply comes as Server-Sent Events (message_start,
 * content_block_start, content_block_delta, content_block_stop,
 * message_delta, message_stop), a few words per delta.
 *
 * Every request body is appended to the file named by FAKE_ANTHROPIC_LOG,
 * one JSON object per line, when that variable is set.
 */

const MODELS_WITHOUT_SAMPLING = '/^claude-(opus-(4-[78]|5)|sonnet-5|haiku-5|fable|mythos)/';

function fail(int $status, string $type, string $message): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode(['type' => 'error', 'error' => ['type' => $type, 'message' => $message]]);
    exit;
}

$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($path !== '/v1/messages' || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    fail(404, 'not_found_error', "No route for {$_SERVER['REQUEST_METHOD']} $path");
}
if (($_SERVER['HTTP_X_API_KEY'] ?? '') === '') {
    fail(401, 'authentication_error', 'x-api-key header is required');
}
if (($_SERVER['HTTP_ANTHROPIC_VERSION'] ?? '') === '') {
    fail(400, 'invalid_request_error', 'anthropic-version header is required');
}

$raw  = (string) file_get_contents('php://input');
$body = json_decode($raw, true);
if (!is_array($body)) {
    fail(400, 'invalid_request_error', 'The request body is not valid JSON');
}
if (($log = getenv('FAKE_ANTHROPIC_LOG')) !== false && $log !== '') {
    file_put_contents($log, json_encode($body) . "\n", FILE_APPEND | LOCK_EX);
}

$model = $body['model'] ?? null;
if (!is_string($model) || $model === '') {
    fail(400, 'invalid_request_error', 'model: Field required');
}
if (!is_int($body['max_tokens'] ?? null) || $body['max_tokens'] < 1) {
    fail(400, 'invalid_request_error', 'max_tokens: Field required');
}
foreach (['temperature', 'top_p', 'top_k'] as $key) {
    if (array_key_exists($key, $body) && preg_match(MODELS_WITHOUT_SAMPLING, $model) === 1) {
        fail(400, 'invalid_request_error', "$key is not supported for this model");
    }
}
$messages = $body['messages'] ?? null;
if (!is_array($messages) || $messages === []) {
    fail(400, 'invalid_request_error', 'messages: at least one message is required');
}

/** The blocks of a message's content (a string is one text block). */
function blocks(mixed $content): array
{
    if (is_string($content)) {
        return [['type' => 'text', 'text' => $content]];
    }
    return is_array($content) ? $content : [];
}

$expected = 'user';
$lastToolUseIds = [];
foreach ($messages as $i => $m) {
    $role = $m['role'] ?? null;
    if ($role !== $expected) {
        fail(400, 'invalid_request_error', "messages.$i.role: expected $expected, got " . json_encode($role));
    }
    $toolUseIds = [];
    foreach (blocks($m['content'] ?? null) as $block) {
        $type = $block['type'] ?? null;
        if ($type === 'tool_use') {
            $toolUseIds[] = $block['id'] ?? '';
        }
        if ($type === 'tool_result' && !in_array($block['tool_use_id'] ?? null, $lastToolUseIds, true)) {
            fail(400, 'invalid_request_error', "messages.$i: tool_result for an unknown tool_use_id " . json_encode($block['tool_use_id'] ?? null));
        }
    }
    $lastToolUseIds = $toolUseIds;
    $expected = $role === 'user' ? 'assistant' : 'user';
}
if (end($messages)['role'] === 'assistant') {
    fail(400, 'invalid_request_error', 'This model does not support assistant message prefill. The conversation must end with a user message.');
}

// ── The answer ──────────────────────────────────────────────────────────────

$last        = blocks(end($messages)['content'] ?? null);
$toolResults = array_values(array_filter($last, fn($b) => ($b['type'] ?? '') === 'tool_result'));
$userText    = implode("\n", array_map(fn($b) => (string) ($b['text'] ?? ''), array_filter($last, fn($b) => ($b['type'] ?? '') === 'text')));

// The user's question: the last text block of a user turn.
$question = '';
foreach ($messages as $m) {
    if ($m['role'] === 'user') {
        foreach (blocks($m['content'] ?? null) as $b) {
            if (($b['type'] ?? '') === 'text' && trim((string) $b['text']) !== '') {
                $question = (string) $b['text'];
            }
        }
    }
}

$content    = [];
$stopReason = 'end_turn';
$tools      = is_array($body['tools'] ?? null) ? $body['tools'] : [];

if ($toolResults !== []) {
    // Name each result by the tool that produced it.
    $names = [];
    foreach (blocks($messages[count($messages) - 2]['content'] ?? null) as $b) {
        if (($b['type'] ?? '') === 'tool_use') {
            $names[$b['id']] = $b['name'];
        }
    }
    $parts = [];
    foreach ($toolResults as $r) {
        $result = $r['content'] ?? '';
        if (is_array($result)) {
            $result = implode('', array_map(fn($c) => (string) ($c['text'] ?? ''), $result));
        }
        $parts[] = ($names[$r['tool_use_id']] ?? 'a tool') . ' returned ' . $result;
    }
    $content[] = ['type' => 'text', 'text' => implode("\n", $parts)];
} elseif ($tools !== []) {
    preg_match('/"([^"]+)"/', $question, $quoted);
    $words    = preg_split('/\W+/', trim($question), -1, PREG_SPLIT_NO_EMPTY) ?: ['x'];
    $fallback = $quoted[1] ?? end($words);
    foreach (array_values($tools) as $n => $tool) {
        $input = new stdClass();
        foreach ($tool['input_schema']['properties'] ?? [] as $prop => $schema) {
            if (!in_array($prop, $tool['input_schema']['required'] ?? [], true)) {
                continue;
            }
            $input->$prop = ($schema['type'] ?? 'string') === 'integer' ? 1 : $fallback;
        }
        $content[] = ['type' => 'tool_use', 'id' => sprintf('toolu_fake_%02d', $n + 1), 'name' => (string) $tool['name'], 'input' => $input];
    }
    $stopReason = 'tool_use';
} else {
    $content[] = ['type' => 'text', 'text' => 'You said: ' . trim($userText)];
}

$id    = 'msg_fake_' . substr(sha1($raw), 0, 12);
$usage = ['input_tokens' => (int) ceil(strlen($raw) / 4), 'output_tokens' => (int) ceil(strlen(json_encode($content)) / 4)];

if (empty($body['stream'])) {
    header('Content-Type: application/json');
    echo json_encode([
        'id' => $id, 'type' => 'message', 'role' => 'assistant', 'model' => $model,
        'content' => $content, 'stop_reason' => $stopReason, 'stop_sequence' => null, 'usage' => $usage,
    ]);
    exit;
}

header('Content-Type: text/event-stream');
header('Cache-Control: no-cache');
$event = static function (string $type, array $data): void {
    echo "event: $type\ndata: " . json_encode(['type' => $type] + $data) . "\n\n";
    flush();
};
$event('message_start', ['message' => [
    'id' => $id, 'type' => 'message', 'role' => 'assistant', 'model' => $model, 'content' => [],
    'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => $usage['input_tokens'], 'output_tokens' => 1],
]]);
foreach ($content as $index => $block) {
    if ($block['type'] === 'text') {
        $event('content_block_start', ['index' => $index, 'content_block' => ['type' => 'text', 'text' => '']]);
        foreach (preg_split('/(?<=\s)/', $block['text']) ?: [] as $piece) {
            $event('content_block_delta', ['index' => $index, 'delta' => ['type' => 'text_delta', 'text' => $piece]]);
        }
    } else {
        $event('content_block_start', ['index' => $index, 'content_block' => ['type' => 'tool_use', 'id' => $block['id'], 'name' => $block['name'], 'input' => new stdClass()]]);
        $event('content_block_delta', ['index' => $index, 'delta' => ['type' => 'input_json_delta', 'partial_json' => json_encode($block['input'])]]);
    }
    $event('content_block_stop', ['index' => $index]);
}
$event('message_delta', ['delta' => ['stop_reason' => $stopReason, 'stop_sequence' => null], 'usage' => ['output_tokens' => $usage['output_tokens']]]);
$event('message_stop', []);
