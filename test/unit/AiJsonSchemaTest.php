<?php

use PHPUnit\Framework\TestCase;
use Taphra\Ai\AbstractProvider;
use Taphra\Ai\AiTool;
use Taphra\Ai\Schema\JsonSchema;
use Taphra\Ai\Schema\JsonSchemaValidator;

#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('ai')]
class AiJsonSchemaTest extends TestCase
{
    public function testEmptyToolSchemaIsSentAsAnObjectWithNoProperties(): void
    {
        $this->assertSame('{"type":"object","properties":{}}', json_encode(JsonSchema::forToolInput([])));
    }

    public function testEmptyNestedPropertiesAreSentAsObjects(): void
    {
        $schema = ['type' => 'object', 'properties' => ['meta' => ['type' => 'object', 'properties' => []]]];
        $this->assertSame(
            '{"type":"object","properties":{"meta":{"type":"object","properties":{}}}}',
            json_encode(JsonSchema::forWire($schema))
        );
    }

    public function testStrictFitNeedsClosedObjectsWithEveryPropertyRequired(): void
    {
        $closed = ['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'required' => ['a'], 'additionalProperties' => false];
        $this->assertTrue(JsonSchema::fitsStrict($closed));
        $this->assertFalse(JsonSchema::fitsStrict(['additionalProperties' => true] + $closed));
        $this->assertFalse(JsonSchema::fitsStrict(['required' => []] + $closed));

        $nestedOpen = $closed;
        $nestedOpen['properties']['b'] = ['type' => 'object', 'properties' => []];
        $nestedOpen['required'][]      = 'b';
        $this->assertFalse(JsonSchema::fitsStrict($nestedOpen));
    }

    public function testCloseObjectsClosesEveryObjectThatSaysNothing(): void
    {
        $schema = ['type' => 'object', 'properties' => ['items' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['x' => ['type' => 'string']]]]]];
        $closed = JsonSchema::closeObjects($schema);
        $this->assertFalse($closed['additionalProperties']);
        $this->assertFalse($closed['properties']['items']['items']['additionalProperties']);
    }

    public function testValidatorChecksTypesRequiredEnumsAndNesting(): void
    {
        $schema = [
            'type'       => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'minLength' => 1],
                'tags' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['a', 'b']]],
                'size' => ['type' => ['integer', 'null']],
            ],
            'required'             => ['name'],
            'additionalProperties' => false,
        ];
        $v = new JsonSchemaValidator();

        $this->assertSame([], $v->errors(['name' => 'x', 'tags' => ['a'], 'size' => null], $schema));
        $this->assertSame([], $v->errors(['name' => 'x', 'tags' => []], $schema));
        $this->assertSame(['$: missing required property "name"'], $v->errors([], $schema));
        $this->assertSame(['$.tags[1]: value is not one of the allowed values'], $v->errors(['name' => 'x', 'tags' => ['a', 'c']], $schema));
        $this->assertSame(['$: unexpected property "extra"'], $v->errors(['name' => 'x', 'extra' => 1], $schema));
        $this->assertSame(['$.size: expected integer or null, got string'], $v->errors(['name' => 'x', 'size' => '3'], $schema));
    }

    public function testValidatorFollowsLocalReferences(): void
    {
        $schema = [
            '$defs'      => ['point' => ['type' => 'object', 'required' => ['x']]],
            'type'       => 'object',
            'properties' => ['at' => ['$ref' => '#/$defs/point']],
        ];
        $v = new JsonSchemaValidator();
        $this->assertTrue($v->isValid(['at' => ['x' => 1]], $schema));
        $this->assertFalse($v->isValid(['at' => ['y' => 1]], $schema));
    }

    public function testRawToolDefinitionsPassThroughBuildToolsPayload(): void
    {
        $provider = new class extends AbstractProvider {
            public function getName(): string { return 'probe'; }
            public function complete(array $messages, array $options = []): array { return []; }
            public function stream(array $messages, array $options = []): \Generator { yield ''; }
            public function embed($input, array $options = []) { return []; }
            protected function extractStreamChunk(array $chunk): ?string { return null; }
            public function anthropicTools(): array { return $this->buildToolsPayload(); }
            public function openAiTools(): array { return $this->buildToolsPayloadOpenAi(); }
            public function tool(string $name): ?AiTool { return $this->findTool($name); }
        };
        $tool = new class extends AiTool {
            public function name(): string        { return 'echo'; }
            public function description(): string { return 'Echo.'; }
            public function inputSchema(): array  { return []; }
            public function execute(array $params) { return $params; }
        };
        $raw = ['type' => 'web_search_20260209', 'name' => 'web_search'];

        $p = $provider->withTools([$tool, $raw]);

        $this->assertSame($raw, $p->anthropicTools()[1]);
        $this->assertSame($raw, $p->openAiTools()[1]);
        $this->assertSame('echo', $p->anthropicTools()[0]['name']);
        $this->assertSame($tool, $p->tool('echo'));
        $this->assertNull($p->tool('web_search'));
    }

    public function testWithToolsRejectsSomethingThatIsNoTool(): void
    {
        $provider = new \Taphra\Ai\OllamaProvider();
        $this->expectException(\InvalidArgumentException::class);
        $provider->withTools(['not a tool']);
    }
}
