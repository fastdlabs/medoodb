<?php

declare(strict_types=1);

namespace FastD\MedooDB;

use RuntimeException;
use Throwable;

class DatabasePool
{
    /**
     * @var array<string, Database> process-wide connections used outside coroutines
     */
    protected array $connections = [];

    /**
     * @var array<string, list<Database>> idle coroutine connections
     */
    protected array $idle = [];

    /**
     * @var array<string, int> connections created per database key
     */
    protected array $connectionCount = [];

    public function __construct(protected array $config, protected int $maxConnections = 20)
    {
        if ($this->maxConnections < 1) {
            throw new RuntimeException('Database pool size must be at least 1.');
        }
    }

    public function getDatabase(string $key, bool $reconnect = false): Database
    {
        if (!isset($this->config[$key])) {
            throw new RuntimeException(sprintf('No set "%s" database', $key));
        }

        if ($this->inCoroutine()) {
            return $this->coroutineDatabase($key, $reconnect);
        }

        if ($reconnect || !isset($this->connections[$key])) {
            $this->connections[$key] = $this->connect($this->config[$key]);
        }

        return $this->connections[$key];
    }

    /**
     * Acquire one connection for the current coroutine.
     *
     * The connection is stored in the coroutine context, so interleaved
     * requests never share a PDO handle, transaction, or lastInsertId state.
     */
    private function coroutineDatabase(string $key, bool $reconnect): Database
    {
        $coroutine = $this->coroutineClass();
        $context = $coroutine::getContext();
        $slot = 'fastd.medoodb.' . $key;

        if ($reconnect && isset($context[$slot])) {
            $database = $context[$slot];
            unset($context[$slot]);
            $this->discard($key, $database);
        }

        if (isset($context[$slot])) {
            return $context[$slot];
        }

        $database = $this->acquire($key);
        $context[$slot] = $database;

        $coroutine::defer(function () use ($context, $slot, $key, $database): void {
            if (!isset($context[$slot])) {
                return;
            }

            unset($context[$slot]);
            $this->release($key, $database);
        });

        return $database;
    }

    private function acquire(string $key): Database
    {
        while (!empty($this->idle[$key])) {
            $database = array_pop($this->idle[$key]);

            if ($this->isHealthy($database)) {
                return $database;
            }

            $this->discard($key, $database);
        }

        $count = $this->connectionCount[$key] ?? 0;

        if ($count >= $this->maxConnections) {
            throw new RuntimeException(sprintf(
                'Database pool "%s" exhausted; max connections: %d.',
                $key,
                $this->maxConnections
            ));
        }

        $this->connectionCount[$key] = $count + 1;

        try {
            return $this->connect($this->config[$key]);
        } catch (Throwable $throwable) {
            $this->connectionCount[$key]--;
            throw $throwable;
        }
    }

    private function release(string $key, Database $database): void
    {
        try {
            if ($database->pdo->inTransaction()) {
                $database->pdo->rollBack();
            }
        } catch (Throwable) {
            $this->discard($key, $database);

            return;
        }

        $this->idle[$key][] = $database;
    }

    private function isHealthy(Database $database): bool
    {
        try {
            $statement = $database->pdo->query('SELECT 1');
            if ($statement !== false) {
                $statement->closeCursor();
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function discard(string $key, Database $database): void
    {
        $this->connectionCount[$key]--;

        try {
            if ($database->pdo->inTransaction()) {
                $database->pdo->rollBack();
            }
        } catch (Throwable) {
            // The connection is already unusable; dropping it is enough.
        }
    }

    /**
     * Whether the current execution is inside a Swoole coroutine.
     */
    private function inCoroutine(): bool
    {
        $coroutine = $this->coroutineClass();

        return $coroutine !== null && $coroutine::getCid() > 0;
    }

    /**
     * Resolve Swoole Coroutine without making it a hard dependency.
     *
     * @return class-string|null
     */
    private function coroutineClass(): ?string
    {
        return class_exists('Swoole\\Coroutine') ? 'Swoole\\Coroutine' : null;
    }

    protected function connect(array $config): Database
    {
        // 支持 SQLite 等使用 'type' 的配置格式
        if (isset($config['type'])) {
            return new Database($config);
        }

        // 原有的 MySQL 配置格式
        return new Database([
            'type'      => $config['adapter'] ?? 'mysql',
            'host'      => $config['host'],
            'database'  => $config['database'],
            'username'  => $config['username'],
            'password'  => $config['password'],
            'charset'   => $config['charset'] ?? 'utf8',
            'port'      => $config['port'] ?? 3306,
            'prefix'    => $config['prefix'] ?? '',
            'option'    => $config['option'] ?? [],
            'command'   => $config['command'] ?? [],
        ]);
    }

    public function initConnections(): void
    {
        foreach ($this->config as $name => $config) {
            $this->connections[$name] = $this->connect($config);
        }
    }
}
