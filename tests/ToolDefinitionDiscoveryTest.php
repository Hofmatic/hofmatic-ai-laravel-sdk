<?php

declare(strict_types=1);

use Hofmatic\AI\Client;
use Hofmatic\AI\Tools\ToolDefinition;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\TestCase;

final class ToolDefinitionDiscoveryTest extends TestCase
{
    public function test_registration_passes_through_read_metadata_and_preserves_ordinary_definitions(): void
    {
        $http = (new Factory)->preventStrayRequests();
        $http->fake(['https://test.example/api/v1/toolsets' => $http->response(['data' => ['id' => 'set-1']], 201)]);
        $discovery = ['selector' => 'op', 'operations' => ['index' => 'discover', 'shape' => 'describe']];
        $outcome = ['selector' => 'op', 'operations' => [
            'fetch' => ['field' => 'state', 'states' => ['found' => 'observation', 'unavailable' => 'failed']],
        ]];
        $knowledge = ['summary' => 'Find locations.', 'details' => 'Use the region name to narrow the matches.',
            'keywords' => ['location', 'region'], 'categories' => ['reference']];
        $schema = ['type' => 'object', 'properties' => ['op' => ['type' => 'string', 'enum' => ['index', 'shape', 'fetch']]]];
        $tools = [
            new ToolDefinition('atlas_lookup', 'Read the atlas.', '1', $schema, 'read', discovery: $discovery, outcome: $outcome, knowledge: $knowledge),
            new ToolDefinition('legacy', 'Read another source.', '1', [], 'read'),
            new ToolDefinition('legacy_metadata', 'Read a source with existing metadata.', '1', $schema, 'read', [], $discovery, $outcome, []),
        ];
        $client = new Client($http, 'https://test.example', 'fixture');
        self::assertSame(['id' => 'set-1'], $client->registerToolset('Test', $tools, 'registration-1'));
        $http->assertSentCount(1);
        $http->assertSent(static function (Request $request) use ($discovery, $outcome, $knowledge, $schema): bool {
            [$atlas, $legacy, $legacyMetadata] = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR)['tools'];

            return $atlas['discovery'] === $discovery && $atlas['outcome'] === $outcome && $atlas['input_schema'] === $schema
                && $atlas['knowledge'] === $knowledge && ! array_key_exists('knowledge', $legacy)
                && ! array_key_exists('discovery', $legacy) && ! array_key_exists('outcome', $legacy)
                && $legacyMetadata['discovery'] === $discovery && $legacyMetadata['outcome'] === $outcome
                && ! array_key_exists('knowledge', $legacyMetadata);
        });
    }
}
