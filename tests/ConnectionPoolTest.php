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

    public function testWaitersCanCreateAfterPrewarmingFails(): void
    {
        $this->inCoroutine(function () {
            $connector = new class extends TestConnector {
                public $gate;
                public $attempts = 0;

                public function connect(array $config)
                {
                    if (++$this->attempts === 1) {
                        $this->gate->pop();
                        throw new RuntimeException('Prewarming failed');
                    }
                    return parent::connect($config);
                }
            };
            $connector->gate = new Coroutine\Channel(1);
            $pool = new ConnectionPool(['minActive' => 1, 'maxActive' => 1, 'maxWaitTime' => 0.5], $connector, []);
            $pool->init();
            $results = new Coroutine\Channel(2);
            try {
                for ($i = 0; $i < 2; $i++) {
                    Coroutine::create(function () use ($pool, $results) {
                        try {
                            $connection = $pool->borrow();
                            $pool->return($connection);
                            $results->push($connection);
                        } catch (Throwable $e) {
                            $results->push($e);
                        }
                    });
                }
                $connector->gate->push(true);
                $first = $results->pop(1);
                self::assertInstanceOf(TestConnection::class, $first);
                self::assertSame($first, $results->pop(1));
                self::assertSame(2, $connector->attempts);
                self::assertSame(1, $pool->getIdleCount());
            } finally {
                $pool->close();
            }
        });
    }

    public function testZeroWaitOnlyFailsWhenPoolIsExhausted(): void
    {
        $this->inCoroutine(function () {
            $pool = new ConnectionPool(['minActive' => 0, 'maxActive' => 1, 'maxWaitTime' => 0], new TestConnector(), []);
            $pool->init();
            try {
                $connection = $pool->borrow();
                $timeout = null;
                Coroutine::create(function () use ($pool, &$timeout) {
                    try {
                        $pool->borrow();
                    } catch (BorrowConnectionTimeoutException $e) {
                        $timeout = $e->getTimeout();
                    } catch (RuntimeException $e) {
                        // Closing the pool also releases the coroutine on a test failure.
                    }
                });
                self::assertSame(0.0, $timeout);
                $pool->return($connection);
                self::assertSame($connection, $pool->borrow());
                $pool->return($connection);
            } finally {
                $pool->close();
            }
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

    public function testDuplicateAndForeignReturnsAreRejected(): void
    {
        $this->inCoroutine(function () {
            $pool = new ConnectionPool(['minActive' => 0, 'maxActive' => 2], new TestConnector(), []);
            $pool->init();
            $connection = $pool->borrow();
            self::assertTrue($pool->return($connection));
            foreach ([$connection, new TestConnection()] as $invalid) {
                try { $pool->return($invalid); self::fail('Expected invalid return exception'); }
                catch (RuntimeException $e) { self::assertStringContainsString('does not belong', $e->getMessage()); }
            }
            self::assertSame(1, $pool->getConnectionCount());
            self::assertSame(1, $pool->getIdleCount());
            $pool->close();
        });
    }

    public function testFailureToConnectDoesNotConsumeCapacity(): void
    {
        $this->inCoroutine(function () {
            $connector = new class extends TestConnector {
                public $fail = true;
                public function connect(array $config) {
                    if ($this->fail) { throw new RuntimeException('connect failed'); }
                    return parent::connect($config);
                }
            };
            $pool = new ConnectionPool(['minActive' => 0, 'maxActive' => 1], $connector, []);
            $pool->init();
            try { $pool->borrow(); self::fail('Expected failure'); } catch (RuntimeException $e) { self::assertSame('connect failed', $e->getMessage()); }
            self::assertSame(0, $pool->getConnectionCount());
            $connector->fail = false;
            $connection = $pool->borrow();
            self::assertSame(1, $pool->getConnectionCount());
            $pool->return($connection);
            $pool->close();
            self::assertSame(0, $pool->getConnectionCount());
        });
    }

    public function testClosedPoolRejectsBorrowAndDiscardsOutstandingConnection(): void
    {
        $this->inCoroutine(function () {
            $connector = new TestConnector();
            $pool = new ConnectionPool(['minActive' => 0, 'maxActive' => 1], $connector, []);
            $pool->init();
            $connection = $pool->borrow();
            $pool->close();
            self::assertFalse($pool->return($connection));
            self::assertSame([$connection], $connector->disconnected);
            self::assertSame(0, $pool->getConnectionCount());
            $this->expectExceptionMessage('Connection pool is closed');
            $pool->borrow();
        });
    }

    public function testCloseWakesWaitingBorrowers(): void
    {
        $this->inCoroutine(function () {
            $pool = new ConnectionPool(['minActive' => 0, 'maxActive' => 1, 'maxWaitTime' => 1], new TestConnector(), []);
            $pool->init();
            $connection = $pool->borrow();
            Coroutine::create(function () use ($pool) { Coroutine::sleep(0.01); $pool->close(); });
            try { $pool->borrow(); self::fail('Expected closed exception'); }
            catch (RuntimeException $e) { self::assertStringContainsString('closed', $e->getMessage()); }
            self::assertFalse($pool->return($connection));
        });
    }

    public function testPrewarmingAndConcurrentBorrowRespectMaximum(): void
    {
        $this->inCoroutine(function () {
            $connector = new class extends TestConnector {
                public function connect(array $config) { Coroutine::sleep(0.02); return parent::connect($config); }
            };
            $pool = new ConnectionPool(['minActive' => 2, 'maxActive' => 2], $connector, []);
            $pool->init();
            $connection = $pool->borrow();
            Coroutine::sleep(0.05);
            self::assertSame(2, $pool->getConnectionCount());
            self::assertCount(2, $connector->created);
            $pool->return($connection);
            $pool->close();
        });
    }

    public function testResetFailureDiscardsConnection(): void
    {
        $this->inCoroutine(function () {
            $connector = new class extends TestConnector {
                public function reset($connection, array $config) { throw new RuntimeException('reset failed'); }
            };
            $pool = new ConnectionPool(['minActive' => 1, 'maxActive' => 1], $connector, []);
            $pool->init();
            try { $pool->borrow(); self::fail('Expected reset failure'); }
            catch (RuntimeException $e) { self::assertSame('reset failed', $e->getMessage()); }
            self::assertSame(0, $pool->getConnectionCount());
            self::assertCount(1, $connector->disconnected);
            $pool->close();
        });
    }

    public function testCloseWhileResettingDiscardsConnection(): void
    {
        $this->inCoroutine(function () {
            $connector = new class extends TestConnector {
                public function reset($connection, array $config) { Coroutine::sleep(0.02); }
            };
            $pool = new ConnectionPool(['minActive' => 1, 'maxActive' => 1], $connector, []);
            $pool->init();
            Coroutine::create(function () use ($pool) { Coroutine::sleep(0.005); $pool->close(); });
            try { $pool->borrow(); self::fail('Expected closed exception'); }
            catch (RuntimeException $e) { self::assertStringContainsString('closed', $e->getMessage()); }
            self::assertSame(0, $pool->getConnectionCount());
            self::assertCount(1, $connector->disconnected);
        });
    }

    public function testCloseDuringConnectionCreationDisposesConnection(): void
    {
        $this->inCoroutine(function () {
            $connector = new class extends TestConnector {
                public function connect(array $config) { Coroutine::sleep(0.02); return parent::connect($config); }
            };
            $pool = new ConnectionPool(['minActive' => 1, 'maxActive' => 1], $connector, []);
            $pool->init();
            $pool->close();
            Coroutine::sleep(0.05);
            self::assertSame(0, $pool->getConnectionCount());
            self::assertCount(1, $connector->disconnected);
        });
    }

    public function testInvalidPoolConfigurationIsRejected(): void
    {
        foreach ([['minActive' => 2, 'maxActive' => 1], ['minActive' => -1], ['maxActive' => 0], ['maxWaitTime' => -1], ['maxIdleTime' => INF], ['idleCheckInterval' => 'bad']] as $config) {
            try { new ConnectionPool($config, new TestConnector(), []); self::fail('Expected invalid configuration'); }
            catch (InvalidArgumentException $e) { self::assertNotSame('', $e->getMessage()); }
        }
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
