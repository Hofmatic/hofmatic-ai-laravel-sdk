<?php

declare(strict_types=1);

use Hofmatic\AI\Client;
use Hofmatic\AI\Tools\ToolDefinition;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\TestCase;

final class ToolDefinitionPaginationTest extends TestCase
{
    public function test_only_an_opted_in_reader_sends_its_offset_and_limit_paths(): void
    {
        $http = (new Factory)->preventStrayRequests();
        $http->fake(['https://test.example/api/v1/toolsets' => Factory::response(['data' => ['id' => 'set']], 201)]);
        $schema = ['type' => 'object', 'properties' => ['page' => ['type' => 'object', 'properties' => [
            'start' => ['type' => 'integer'], 'size' => ['type' => 'integer'],
        ]]]];
        $pagination = ['offset' => ['page', 'start'], 'limit' => ['page', 'size']];
        $knowledge = ['summary' => 'Fictional timetable'];
        $client = new Client($http, 'https://test.example', 'fixture');
        $client->registerToolset('Journey', [
            new ToolDefinition('journeys', 'Read journeys.', '1', $schema, 'read', pagination: $pagination),
            new ToolDefinition('stations', 'Read stations.', '1', $schema, 'read', [], [], [], $knowledge),
        ], 'register-tests');
        $http->assertSentCount(1);
        $http->assertSent(static function (Request $request) use ($pagination, $knowledge, $schema): bool {
            [$paged, $direct] = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR)['tools'];

            return $paged['pagination'] === $pagination && $paged['input_schema'] === $schema
                && ! array_key_exists('pagination', $direct) && $direct['knowledge'] === $knowledge;
        });
    }
}
