<?php

declare(strict_types=1);

use FastD\MedooDB\DatabasePool;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Coroutine\WaitGroup;

final class DatabasePoolCoroutineTest extends TestCase
{
    private array $config;

    protected function setUp(): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is required.');
        }

        $this->config = include __DIR__ . '/database.php';
    }

    public function testFpmStyleCallsKeepTheSharedConnection(): void
    {
        $pool = new DatabasePool($this->config);

        $this->assertSame($pool->getDatabase('local'), $pool->getDatabase('local'));
    }

    public function testSameCoroutineKeepsOneConnection(): void
    {
        $pool = new DatabasePool($this->config);
        $same = false;

        Coroutine\run(function () use ($pool, &$same): void {
            $same = $pool->getDatabase('local') === $pool->getDatabase('local');
        });

        $this->assertTrue($same);
    }

    public function testConcurrentCoroutinesDoNotShareConnections(): void
    {
        $pool = new DatabasePool($this->config, 2);
        $first = null;
        $second = null;
        $channel = new Channel(1);

        Coroutine\run(function () use ($pool, &$first, &$second, $channel): void {
            $waitGroup = new WaitGroup();

            $waitGroup->add();
            Coroutine::create(function () use ($pool, &$first, $channel, $waitGroup): void {
                $first = $pool->getDatabase('local');
                $channel->push(true);
                Coroutine::sleep(0.02);
                $waitGroup->done();
            });

            $waitGroup->add();
            Coroutine::create(function () use ($pool, &$second, $channel, $waitGroup): void {
                $channel->pop();
                $second = $pool->getDatabase('local');
                $waitGroup->done();
            });

            $waitGroup->wait();
        });

        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertNotSame($first, $second);
    }

    public function testPoolSizeMustBePositive(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Database pool size must be at least 1.');

        new DatabasePool($this->config, 0);
    }

    public function testIdleConnectionIsReusedAfterCoroutineEnds(): void
    {
        $pool = new DatabasePool($this->config, 1);
        $first = null;
        $second = null;

        Coroutine\run(function () use ($pool, &$first): void {
            $first = $pool->getDatabase('local');
        });

        Coroutine\run(function () use ($pool, &$second): void {
            $second = $pool->getDatabase('local');
        });

        $this->assertSame($first, $second);
    }

    public function testReconnectInCoroutineReplacesConnection(): void
    {
        $pool = new DatabasePool($this->config, 2);
        $first = null;
        $reconnected = null;

        Coroutine\run(function () use ($pool, &$first, &$reconnected): void {
            $first = $pool->getDatabase('local');
            $reconnected = $pool->getDatabase('local', true);
        });

        $this->assertNotSame($first, $reconnected);
    }

    public function testReleaseRollsBackOpenTransaction(): void
    {
        $pool = new DatabasePool($this->config, 1);
        $inTransaction = null;

        Coroutine\run(function () use ($pool): void {
            $database = $pool->getDatabase('local');
            $database->pdo->beginTransaction();
        });

        Coroutine\run(function () use ($pool, &$inTransaction): void {
            $inTransaction = $pool->getDatabase('local')->pdo->inTransaction();
        });

        $this->assertFalse($inTransaction);
    }

    public function testPoolExhaustionThrows(): void
    {
        $pool = new DatabasePool($this->config, 1);
        $started = new Channel(1);
        $error = null;

        Coroutine\run(function () use ($pool, $started, &$error): void {
            Coroutine::create(function () use ($pool, $started): void {
                $pool->getDatabase('local');
                $started->push(true);
                Coroutine::sleep(0.02);
            });

            $started->pop();

            try {
                $pool->getDatabase('local');
            } catch (RuntimeException $exception) {
                $error = $exception;
            }
        });

        $this->assertInstanceOf(RuntimeException::class, $error);
        $this->assertStringContainsString('exhausted', $error->getMessage());
    }
}
