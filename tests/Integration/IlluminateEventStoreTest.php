<?php

declare(strict_types=1);

namespace EKvedaras\DCBEventStoreIlluminate\Tests\Integration;

use EKvedaras\DCBEventStoreIlluminate\CommitRetries\BackoffExponentially;
use EKvedaras\DCBEventStoreIlluminate\IlluminateEventStoreConfiguration;
use EKvedaras\DCBEventStoreIlluminate\Tests\OrchestraTestBench;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\CoversClass;
use EKvedaras\DCBEventStoreIlluminate\IlluminateEventStore;

use Webmozart\Assert\Assert;

use Wwwision\DCBEventStore\Event\Event;
use Wwwision\DCBEventStore\Event\Events;
use Wwwision\DCBEventStore\Query\Query;
use Wwwision\DCBEventStore\ReadOptions;
use Wwwision\DCBEventStore\Tests\Integration\EventStoreTestBase;

#[CoversClass(IlluminateEventStore::class)]
final class IlluminateEventStoreTest extends EventStoreTestBase
{
    use OrchestraTestBench;

    protected function createEventStore(): IlluminateEventStore
    {
        $connection = DB::connection('testing');
        Assert::isInstanceOf($connection, Connection::class);
        $eventStoreConfig = IlluminateEventStoreConfiguration::create($connection, config('dcb_event_store.events_table_name'))
            ->withClock($this->getTestClock())
            ->withBackoffStrategy(
                new BackoffExponentially(
                    maxAttempts: 20,
                    rate:        4,
                )
            );
        $eventStore = new IlluminateEventStore($eventStoreConfig);
        $connection->table(config('dcb_event_store.events_table_name'))->truncate();

        Sleep::fake();

        return $eventStore;
    }

    public function test_append_returns_its_own_position_when_another_append_commits_before_it(): void
    {
        $eventStore = $this->createEventStore();
        $connection = DB::connection('testing');
        if ($connection instanceof SQLiteConnection) {
            self::markTestSkipped('SQLite allows only one writer at a time');
        }

        config()->set('database.connections.concurrent', config('database.connections.testing'));
        $concurrentConnection = DB::connection('concurrent');
        Assert::isInstanceOf($concurrentConnection, Connection::class);
        $concurrentEventStore = IlluminateEventStore::create($concurrentConnection, config('dcb_event_store.events_table_name'));

        $concurrentPosition = null;
        $connection->listen(function (QueryExecuted $query) use ($concurrentEventStore, &$concurrentPosition): void {
            if ($query->connectionName === 'testing' && $concurrentPosition === null && str_contains($query->sql, 'insert into')) {
                $concurrentPosition = $concurrentEventStore->append(Event::create('Concurrent', '{}'));
            }
        });

        $position = $eventStore->append(Events::fromArray([Event::create('First', '{}'), Event::create('Last', '{}')]));

        self::assertNotNull($concurrentPosition);
        self::assertGreaterThan($position->value, $concurrentPosition->value);
        self::assertSame('Last', $eventStore->read(Query::all(), ReadOptions::create(from: $position, limit: 1))->first()?->event->type->value);
    }
}