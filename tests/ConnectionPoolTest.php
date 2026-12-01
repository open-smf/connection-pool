<?php

use PHPUnit\Framework\TestCase;
use Smf\ConnectionPool\BorrowConnectionTimeoutException;
use Smf\ConnectionPool\ConnectionPool;
use Smf\ConnectionPool\ConnectionPoolTrait;
use Smf\ConnectionPool\Connectors\ConnectorInterface;
use Swoole\Coroutine;

class TestConnection
{
    public $connected = true;
}

class TestConnector implements ConnectorInterface
{
    public $created = [];
    public $disconnected = [];
    public $reset = [];
    public $configs = [];

    public function connect(array $config) { $this->configs[] = $config; return $this->created[] = new TestConnection(); }
    public function disconnect($connection) { $connection->connected = false; $this->disconnected[] = $connection; }
    public function isConnected($connection): bool { return $connection->connected; }
    public function reset($connection, array $config) { $this->reset[] = [$connection, $config]; }
    public function validate($connection): bool { return $connection instanceof TestConnection; }
}

class InspectablePool extends ConnectionPool
{
    public function interval() { return $this->idleCheckInterval; }
    public function age($connection, $time) { $this->lastActiveTime[$connection] = $time; }
    public function balance() { return $this->startBalanceTimer(1); }
}

class PoolRegistry { use ConnectionPoolTrait; }

class ConnectionPoolTest extends TestCase
{
    private function inCoroutine(callable $test): void
    {
        $error = null;
        Coroutine\run(function () use ($test, &$error) {
            try { $test(); } catch (Throwable $e) { $error = $e; }
        });
        if ($error) { throw $error; }
    }

    public function testRequiresInitializationAndValidReturnType(): void
    {
        $pool = new ConnectionPool([], new TestConnector(), []);
        self::assertFalse($pool->close());
        try { $pool->borrow(); self::fail('Expected exception'); } catch (RuntimeException $e) { self::assertStringContainsString('initialize', $e->getMessage()); }
        try { $pool->return(new stdClass()); self::fail('Expected exception'); } catch (RuntimeException $e) { self::assertStringContainsString('unexpected type', $e->getMessage()); }
        try { $pool->return(new TestConnection()); self::fail('Expected exception'); } catch (RuntimeException $e) { self::assertStringContainsString('initialize', $e->getMessage()); }
    }

    public function testInitializationBorrowReturnAndClose(): void
    {
        $this->inCoroutine(function () {
            $connector = new TestConnector();
            $pool = new InspectablePool(['minActive' => 2, 'maxActive' => 3, 'idleCheckInterval' => 1], $connector, ['name' => 'test']);
            self::assertSame(10, $pool->interval());
            self::assertTrue($pool->init());
            self::assertFalse($pool->init());
            self::assertSame(2, $pool->getConnectionCount());
            self::assertSame(2, $pool->getIdleCount());
            $first = $pool->borrow();
            self::assertSame([[$first, ['name' => 'test']]], $connector->reset);
            $second = $pool->borrow();
            $third = $pool->borrow();
            self::assertSame(3, $pool->getConnectionCount());
            self::assertSame([['name' => 'test'], ['name' => 'test'], ['name' => 'test']], $connector->configs);
            self::assertTrue($pool->return($first));
            self::assertTrue($pool->return($second));
            self::assertTrue($pool->return($third));
            self::assertSame(3, $pool->getIdleCount());
            self::assertTrue($pool->close());
            self::assertFalse($pool->close());
            self::assertCount(3, $connector->disconnected);
        });
    }

    public function testTimeoutIncludesConfiguredWaitAndCounts(): void
    {
        $this->inCoroutine(function () {
            $pool = new ConnectionPool(['minActive' => 0, 'maxActive' => 1, 'maxWaitTime' => 0.001], new TestConnector(), []);
            $pool->init();
            $connection = $pool->borrow();
            try {
                $pool->borrow();
                self::fail('Expected timeout');
            } catch (BorrowConnectionTimeoutException $e) {
                self::assertSame(0.001, $e->getTimeout());
                self::assertStringContainsString('connections in pool: 0, all connections: 1', $e->getMessage());
            } finally {
                $pool->return($connection);
                $pool->close();
            }
        });
    }

    public function testWaitingBorrowReceivesReturnedConnection(): void
    {
        $this->inCoroutine(function () {
            $connector = new TestConnector();
            $pool = new ConnectionPool(['minActive' => 0, 'maxActive' => 1, 'maxWaitTime' => 1], $connector, []);
            $pool->init();
            $connection = $pool->borrow();
            Coroutine::create(function () use ($pool, $connection) {
                Coroutine::sleep(0.01);
                $pool->return($connection);
            });
            self::assertSame($connection, $pool->borrow());
            self::assertCount(1, $connector->created);
            self::assertSame([[$connection, []]], $connector->reset);
            $pool->return($connection);
            $pool->close();
        });
    }

    public function testDisconnectedConnectionIsReplaced(): void
    {
        $this->inCoroutine(function () {
            $connector = new TestConnector();
            $pool = new ConnectionPool(['minActive' => 1, 'maxActive' => 1], $connector, []);
            $pool->init();
            $old = $connector->created[0];
            $old->connected = false;
            $new = $pool->borrow();
            self::assertNotSame($old, $new);
            self::assertSame([$old], $connector->disconnected);
            self::assertSame(1, $pool->getConnectionCount());
            self::assertSame([], $connector->reset);
            $pool->return($new);
            $pool->close();
        });
    }

    public function testReturnToFullPoolDiscardsConnection(): void
    {
        $this->inCoroutine(function () {
            $connector = new TestConnector();
            $pool = new ConnectionPool(['minActive' => 1, 'maxActive' => 1], $connector, []);
            $pool->init();
            $extra = new TestConnection();
            self::assertFalse($pool->return($extra));
            self::assertSame([$extra], $connector->disconnected);
            $pool->close();
        });
    }

    public function testBalancerRemovesExpiredConnectionsButKeepsMinimumAndRecentOnes(): void
    {
        $this->inCoroutine(function () {
            $connector = new TestConnector();
            $pool = new InspectablePool(['minActive' => 1, 'maxActive' => 3, 'maxIdleTime' => 30], $connector, []);
            $pool->init();
            $first = $pool->borrow();
            $recent = $pool->borrow();
            $last = $pool->borrow();
            $pool->return($recent);
            $pool->return($first);
            $pool->return($last);
            $pool->age($first, time() - 60);
            $pool->age($last, time() - 60);
            $timer = $pool->balance();
            Coroutine::sleep(1.05);
            swoole_timer_clear($timer);
            self::assertSame(1, $pool->getConnectionCount());
            self::assertSame(1, $pool->getIdleCount());
            self::assertSame([$first, $last], $connector->disconnected);
            self::assertSame($recent, $pool->borrow());
            $pool->return($recent);
            $pool->close();
        });
    }

    public function testRegistryClosesSelectedAndAllPools(): void
    {
        $this->inCoroutine(function () {
            $registry = new PoolRegistry();
            $a = new ConnectionPool(['minActive' => 1], new TestConnector(), []);
            $b = new ConnectionPool(['minActive' => 1], new TestConnector(), []);
            $a->init(); $b->init();
            $registry->addConnectionPool('a', $a); $registry->addConnectionPool('b', $b);
            self::assertSame($a, $registry->getConnectionPool('a'));
            self::assertTrue($registry->closeConnectionPool('a'));
            $registry->closeConnectionPools();
            self::assertFalse($b->close());
        });
    }

    public function testTimeoutExceptionSetterIsChainable(): void
    {
        $exception = new BorrowConnectionTimeoutException();
        self::assertSame($exception, $exception->setTimeout(2.5));
        self::assertSame(2.5, $exception->getTimeout());
    }
}
