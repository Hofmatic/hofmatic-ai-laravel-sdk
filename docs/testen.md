# Testen met Laravel

[HofmaticAI Laravel SDK](../README.md#handleiding)

Gebruik Http::fake() voor een geslaagde aanvraag, een weigering en herstel na een storing.

## Verkeer buiten de test blokkeren

Plaats dit voorbeeld in een Laravel-test die de applicatie opstart. `Http::preventStrayRequests()` blokkeert onverwachte verzoeken. De client gebruikt een fictieve sleutel en de HTTP-factory uit dezelfde Laravel-container.

```php
use Hofmatic\AI\Client;
use Illuminate\Support\Facades\Http;

Http::preventStrayRequests();
Http::fake([
    'https://voorbeeld.hofmaticapp.com/api/v1/context' => Http::response([
        'data' => ['environment' => 'test', 'abilities' => ['tasks:read']],
    ]),
]);

$client = new Client(app(\Illuminate\Http\Client\Factory::class),
    'https://voorbeeld.hofmaticapp.com', 'test-key');

$this->assertSame('test', $client->get('context')['environment']);
Http::assertSentCount(1);
```

## Een taak simuleren

Gebruik een nieuwe test. Deze respons bevat de vereiste velden van `Task`. Controleer naast de status ook de URL, de referentie en de idempotentiesleutel. Er wordt geen model aangeroepen.

```php
use Hofmatic\AI\Client;
use Hofmatic\AI\Data\TaskRequest;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

Http::preventStrayRequests();
Http::fake([
    'https://voorbeeld.hofmaticapp.com/api/v1/tasks' => Http::response([
        'data' => [
            'id' => 'task-1', 'status' => 'queued',
            'reference' => 'notitie-01', 'subject_ref' => 'overleg-01',
            'created_at' => '2026-01-01T10:00:00Z',
            'updated_at' => '2026-01-01T10:00:00Z',
        ],
    ], 202),
]);

$client = new Client(app(Factory::class), 'https://voorbeeld.hofmaticapp.com', 'test-key');
$request = new TaskRequest('notitie-01', 'Vat de notitie samen.', 'overleg-01');
$task = $client->startTask($request, 'start-notitie-01');

$this->assertSame('queued', $task->status);
Http::assertSent(fn (Request $request) =>
    $request->method() === 'POST'
    && $request->url() === 'https://voorbeeld.hofmaticapp.com/api/v1/tasks'
    && $request['reference'] === 'notitie-01'
    && $request->hasHeader('Idempotency-Key', 'start-notitie-01')
);
```

## Een weigering controleren

Controleer dat een eerste 403 onmiddellijk aan de aanroeper wordt doorgegeven. Dit voorbeeld gebruikt een aparte Laravel-test.

```php
use Hofmatic\AI\Client;
use Hofmatic\AI\Exceptions\ApiException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

Http::preventStrayRequests();
Http::fake(['*/api/v1/tasks/task-1' => Http::response([], 403)]);
$client = new Client(app(Factory::class), 'https://voorbeeld.hofmaticapp.com', 'test-key');

try {
    $client->task('task-1');
    $this->fail('Een weigering werd verwacht.');
} catch (ApiException $error) {
    $this->assertSame(403, $error->status);
    $this->assertFalse($error->isTemporary());
}
Http::assertSentCount(1);
```

## Testen na een tijdelijke storing

Gebruik in een afzonderlijke test een response-reeks met eerst 503 en daarna een geldige reactie. Controleer beide aanvragen met `Http::assertSentCount()`. Voor een mutatie horen de invoer en idempotentiesleutel gelijk te blijven.

```php
use Hofmatic\AI\Client;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

Http::preventStrayRequests();
Http::fake(['*/api/v1/context' => Http::sequence()
    ->push([], 503)
    ->push(['data' => ['environment' => 'test']], 200),
]);
$client = new Client(app(Factory::class), 'https://voorbeeld.hofmaticapp.com', 'test-key');
$this->assertSame('test', $client->get('context')['environment']);
Http::assertSentCount(2);
```
