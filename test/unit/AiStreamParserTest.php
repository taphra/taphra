<?php

use PHPUnit\Framework\TestCase;
use Taphra\Ai\Stream\NdjsonParser;
use Taphra\Ai\Stream\SseParser;

#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('ai')]
class AiStreamParserTest extends TestCase
{
    private function feedAll(\Taphra\Ai\Stream\StreamParser $parser, array $chunks): array
    {
        $events = [];
        foreach ($chunks as $chunk) {
            array_push($events, ...$parser->feed($chunk));
        }
        array_push($events, ...$parser->finish());
        return $events;
    }

    public function testSseEventsSplitAcrossChunksAreReassembled(): void
    {
        $body   = "event: content_block_delta\ndata: {\"type\":\"content_block_delta\",\"delta\":{\"text\":\"Hel\"}}\n\n"
                . "data: {\"type\":\"content_block_delta\",\"delta\":{\"text\":\"lo\"}}\n\n";
        $chunks = str_split($body, 7);

        $events = $this->feedAll(new SseParser(), $chunks);

        $this->assertCount(2, $events);
        $this->assertSame('Hel', $events[0]['delta']['text']);
        $this->assertSame('lo', $events[1]['delta']['text']);
    }

    public function testSseEventIsReturnedAsSoonAsItsBlankLineArrives(): void
    {
        $parser = new SseParser();
        $this->assertSame([], $parser->feed('data: {"a":1}'));
        $this->assertSame([], $parser->feed("\n"));
        $this->assertSame([['a' => 1]], $parser->feed("\n"));
    }

    public function testSseHandlesCrlfCommentsAndMultiLineData(): void
    {
        $body = ": keep-alive\r\n\r\ndata: {\"a\":\r\ndata: 1}\r\n\r\n";
        // Split right between CR and LF to check a lone CR at a chunk end is not taken as a line end.
        $cut    = strpos($body, "\r\ndata: 1") + 1;
        $this->assertSame("\r", substr($body, $cut - 1, 1));
        $events = $this->feedAll(new SseParser(), [substr($body, 0, $cut), substr($body, $cut)]);
        $this->assertSame([['a' => 1]], $events);
    }

    public function testSseEventNameIsAddedWhenTheDataHasNone(): void
    {
        $events = $this->feedAll(new SseParser(), ["event: ping\ndata: {\"n\":1}\n\n"]);
        $this->assertSame([['n' => 1, 'event' => 'ping']], $events);
    }

    public function testSseDoneEndsTheStream(): void
    {
        $parser = new SseParser();
        $events = $parser->feed("data: {\"a\":1}\n\ndata: [DONE]\n\ndata: {\"a\":2}\n\n");
        $this->assertSame([['a' => 1]], $events);
        $this->assertTrue($parser->done());
        $this->assertSame([], $parser->finish());
    }

    public function testSseLastEventWithoutTrailingBlankLineIsKept(): void
    {
        $events = $this->feedAll(new SseParser(), ['data: {"a":1}']);
        $this->assertSame([['a' => 1]], $events);
    }

    public function testNdjsonLinesSplitAcrossChunksAreReassembled(): void
    {
        $body   = "{\"message\":{\"content\":\"Hel\"},\"done\":false}\n{\"message\":{\"content\":\"lo\"},\"done\":false}\n{\"done\":true,\"eval_count\":2}\n";
        $events = $this->feedAll(new NdjsonParser(), str_split($body, 5));

        $this->assertCount(3, $events);
        $this->assertSame('Hel', $events[0]['message']['content']);
        $this->assertSame('lo', $events[1]['message']['content']);
        $this->assertTrue($events[2]['done']);
    }

    public function testNdjsonLastLineWithoutNewlineIsKept(): void
    {
        $events = $this->feedAll(new NdjsonParser(), ['{"done":true}']);
        $this->assertSame([['done' => true]], $events);
    }
}
