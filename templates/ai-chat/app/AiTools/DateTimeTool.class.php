<?php
namespace App\AiTools;

use Taphra\Ai\AiTool;

/**
 * An example tool: the server's date, time and time zone. Give it to an
 * agent with AI::agent()->registerTool(new DateTimeTool()).
 */
class DateTimeTool extends AiTool
{
    /** The name the model calls the tool by. */
    public function name(): string
    {
        return 'get_current_datetime';
    }

    /** Tells the model what the tool does, so it knows when to call it. */
    public function description(): string
    {
        return 'Returns the current date, time and time zone of the server.';
    }

    /**
     * JSON Schema of the tool's input: an object with no properties (the tool
     * takes no input). properties is a stdClass so it encodes as {} rather than [].
     */
    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => new \stdClass()];
    }

    /**
     * Run the tool: the server's current date and time (Y-m-d H:i:s) and its
     * time zone name. $params is ignored.
     *
     * @return array{datetime: string, timezone: string}
     */
    public function execute(array $params): array
    {
        return [
            'datetime' => date('Y-m-d H:i:s'),
            'timezone' => date_default_timezone_get(),
        ];
    }
}
