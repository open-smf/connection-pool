<?php

namespace Swoole\Coroutine {
    if (!class_exists(MySQL::class)) {
        class MySQL {
            public static $result = true;
            public $connected = true, $connect_errno = 42, $connect_error = 'mysql error', $config, $closed = false;
            public function connect($config) { $this->config = $config; return self::$result; }
            public function close() { $this->closed = true; }
        }
    }
    if (!class_exists(Redis::class)) {
        class Redis {
            public static $result = true;
            public $connected = true, $errCode = 42, $errMsg = 'redis error', $calls = [];
            public function __construct($options = []) { $this->calls[] = ['options', $options]; }
            public function connect($host, $port) { $this->calls[] = ['connect', $host, $port]; return self::$result; }
            public function auth($password) { $this->calls[] = ['auth', $password]; }
            public function select($database) { $this->calls[] = ['select', $database]; }
            public function setDefer($value) { $this->calls[] = ['defer', $value]; }
            public function close() { $this->calls[] = ['close']; }
        }
    }
    if (!class_exists(PostgreSQL::class)) {
        class PostgreSQL {
            public static $result = true;
            public $error = 'postgres error', $connectionString;
            public function connect($string) { $this->connectionString = $string; return self::$result; }
        }
    }
}
namespace {
    if (!class_exists('Redis')) {
        class Redis {
            public static $result = true;
            public $calls = [], $connected = true;
            public function connect($host, $port, $timeout) { $this->calls[] = ['connect', $host, $port, $timeout]; return self::$result; }
            public function auth($password) { $this->calls[] = ['auth', $password]; }
            public function select($database) { $this->calls[] = ['select', $database]; }
            public function setOption($key, $value) { $this->calls[] = ['option', $key, $value]; }
            public function close() { $this->calls[] = ['close']; }
            public function isConnected() { return $this->connected; }
            public function getLastError() { return 'redis error'; }
        }
    }

    use PHPUnit\Framework\TestCase;
    use Smf\ConnectionPool\Connectors\CoroutineMySQLConnector;
    use Smf\ConnectionPool\Connectors\CoroutinePostgreSQLConnector;
    use Smf\ConnectionPool\Connectors\CoroutineRedisConnector;
    use Smf\ConnectionPool\Connectors\PDOConnector;
    use Smf\ConnectionPool\Connectors\PhpRedisConnector;

    class ConnectorTest extends TestCase
    {
        private function requireDouble(string $class): void
        {
            if ((new ReflectionClass($class))->isInternal()) {
                self::markTestSkipped('This test requires the connector extension class to be absent.');
            }
            $class::$result = true;
        }

        public function testMysqlConnector(): void
        {
            $this->requireDouble(\Swoole\Coroutine\MySQL::class);
            $connector = new CoroutineMySQLConnector();
            $connection = $connector->connect(['host' => 'db']);
            self::assertSame(['host' => 'db'], $connection->config);
            self::assertTrue($connector->validate($connection));
            self::assertFalse($connector->validate(new stdClass()));
            self::assertTrue($connector->isConnected($connection));
            $connection->connected = false;
            self::assertFalse($connector->isConnected($connection));
            $connector->reset($connection, []);
            $connector->disconnect($connection);
            self::assertTrue($connection->closed);
            \Swoole\Coroutine\MySQL::$result = false;
            $this->expectExceptionMessage('Failed to connect MySQL server: [42] mysql error');
            $connector->connect([]);
        }

        public function testPostgresqlConnector(): void
        {
            $this->requireDouble(\Swoole\Coroutine\PostgreSQL::class);
            $connector = new CoroutinePostgreSQLConnector();
            try { $connector->connect([]); self::fail('Expected missing config exception'); } catch (InvalidArgumentException $e) { self::assertStringContainsString('connection_string', $e->getMessage()); }
            $connection = $connector->connect(['connection_strings' => 'host=db']);
            self::assertSame('host=db', $connection->connectionString);
            self::assertTrue($connector->validate($connection));
            self::assertFalse($connector->validate(new stdClass()));
            self::assertTrue($connector->isConnected($connection));
            $connector->reset($connection, []);
            $connector->disconnect($connection);
            \Swoole\Coroutine\PostgreSQL::$result = false;
            $this->expectExceptionMessage('Failed to connect PostgreSQL server: postgres error');
            $connector->connect(['connection_strings' => 'bad']);
        }

        public function testCoroutineRedisConnector(): void
        {
            $this->requireDouble(\Swoole\Coroutine\Redis::class);
            $connector = new CoroutineRedisConnector();
            $connection = $connector->connect(['host' => 'db', 'port' => 123, 'password' => 123, 'database' => 0, 'options' => ['x' => 1]]);
            self::assertSame([['options', ['x' => 1]], ['connect', 'db', 123], ['auth', '123'], ['select', 0]], $connection->calls);
            self::assertTrue($connector->validate($connection));
            self::assertFalse($connector->validate(new stdClass()));
            self::assertTrue($connector->isConnected($connection));
            $connection->connected = false;
            self::assertFalse($connector->isConnected($connection));
            $connector->reset($connection, ['database' => 2]);
            $connector->reset($connection, []);
            $connector->disconnect($connection);
            self::assertSame([['defer', false], ['select', 2], ['defer', false], ['close']], array_slice($connection->calls, 4));
            $empty = $connector->connect(['host' => 'db', 'port' => 123, 'password' => '']);
            self::assertCount(2, $empty->calls);
            \Swoole\Coroutine\Redis::$result = false;
            $this->expectExceptionMessage('Failed to connect Redis server: [42] redis error');
            $connector->connect(['host' => 'db', 'port' => 123]);
        }

        public function testPhpRedisConnector(): void
        {
            $this->requireDouble(\Redis::class);
            $connector = new PhpRedisConnector();
            $connection = $connector->connect(['host' => 'db', 'port' => 123, 'timeout' => 3, 'password' => 123, 'database' => 0, 'options' => [1 => 'value']]);
            self::assertSame([['connect', 'db', 123, 3], ['auth', '123'], ['select', 0], ['option', 1, 'value']], $connection->calls);
            self::assertTrue($connector->validate($connection));
            self::assertFalse($connector->validate(new stdClass()));
            self::assertTrue($connector->isConnected($connection));
            $connection->connected = false;
            self::assertFalse($connector->isConnected($connection));
            $connector->reset($connection, ['database' => 2]);
            $connector->reset($connection, []);
            $connector->disconnect($connection);
            self::assertSame([['select', 2], ['close']], array_slice($connection->calls, 4));
            $empty = $connector->connect(['host' => 'db', 'port' => 123, 'password' => '']);
            self::assertSame([['connect', 'db', 123, 10]], $empty->calls);
            \Redis::$result = false;
            $this->expectExceptionMessage('Failed to connect Redis server: redis error');
            $connector->connect(['host' => 'db', 'port' => 123]);
        }
    }
}
