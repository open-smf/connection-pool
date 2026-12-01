<?php

require __DIR__ . '/../bootstrap.php';

use Smf\ConnectionPool\BorrowConnectionTimeoutException;
use Smf\ConnectionPool\ConnectionPool;
use Smf\ConnectionPool\Connectors\PDOConnector;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;

$dsn = getenv('MYSQL_TEST_DSN');
if (!$dsn) {
    fwrite(STDERR, "Set MYSQL_TEST_DSN to a dedicated MySQL test instance.\n");
    exit(1);
}
$config = [
    'dsn' => $dsn,
    'username' => getenv('MYSQL_TEST_USER') ?: '',
    'password' => getenv('MYSQL_TEST_PASSWORD') ?: '',
    'options' => [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
];

function ensure($condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

Swoole\Runtime::enableCoroutine();
Coroutine\run(function () use ($config) {
    $pool = new ConnectionPool(['minActive' => 0, 'maxActive' => 5, 'maxWaitTime' => 10], new PDOConnector(), $config);
    $pool->init();
    $done = new Channel(100);
    $active = [];
    $errors = [];
    $operations = 0;
    $peak = 0;
    $started = microtime(true);
    for ($worker = 0; $worker < 100; $worker++) {
        Coroutine::create(function () use ($pool, $done, &$active, &$errors, &$operations, &$peak) {
            try {
                for ($iteration = 0; $iteration < 20; $iteration++) {
                    $connection = $pool->borrow();
                    $id = spl_object_id($connection);
                    ensure(!isset($active[$id]), 'Connection was borrowed concurrently by two workers');
                    $active[$id] = true;
                    $peak = max($peak, count($active));
                    ensure($pool->getConnectionCount() <= 5, 'Connection count exceeded maxActive');
                    ensure((int) $connection->query('SELECT 1')->fetchColumn() === 1, 'Query failed');
                    Coroutine::sleep(0.001);
                    unset($active[$id]);
                    ensure($pool->return($connection), 'Returning a connection failed');
                    $operations++;
                }
            } catch (Throwable $e) {
                $errors[] = get_class($e) . ': ' . $e->getMessage();
            } finally {
                $done->push(true);
            }
        });
    }
    for ($worker = 0; $worker < 100; $worker++) {
        ensure($done->pop(30) === true, 'Worker did not finish');
    }
    ensure(!$errors, implode("\n", $errors));
    ensure($operations === 2000 && !$active, 'Not all borrow and return operations completed');
    ensure($pool->getConnectionCount() <= 5 && $pool->getIdleCount() === $pool->getConnectionCount(), 'Pool counts disagree');
    printf("PASS %d borrow/return operations, peak %d, %.3f seconds\n", $operations, $peak, microtime(true) - $started);
    $pool->close();

    $pool = new ConnectionPool(['minActive' => 0, 'maxActive' => 1, 'maxWaitTime' => 0.05], new PDOConnector(), $config);
    $pool->init();
    $connection = $pool->borrow();
    $started = microtime(true);
    try {
        $pool->borrow();
        throw new RuntimeException('Expected timeout');
    } catch (BorrowConnectionTimeoutException $e) {
        ensure(microtime(true) - $started >= 0.04, 'Timeout occurred too early');
    }
    ensure($pool->return($connection), 'Could not return connection after timeout');
    echo "PASS exhausted pool timeout and recovery\n";
    $pool->close();

    $pool = new ConnectionPool(['minActive' => 0, 'maxActive' => 1, 'maxWaitTime' => 5], new PDOConnector(), $config);
    $pool->init();
    $connection = $pool->borrow();
    $waiter = new Channel(1);
    Coroutine::create(function () use ($pool, $waiter) {
        try {
            $pool->borrow();
            $waiter->push('unexpected success');
        } catch (Throwable $e) {
            $waiter->push($e->getMessage());
        }
    });
    Coroutine::sleep(0.01);
    $pool->close();
    ensure(strpos($waiter->pop(1), 'closed') !== false, 'Closing did not wake the waiter');
    ensure(!$pool->return($connection), 'Returned connection was accepted after close');
    echo "PASS close wakes waiting borrower\n";

    $pool = new ConnectionPool(['minActive' => 0, 'maxActive' => 1, 'maxWaitTime' => 3], new PDOConnector(), $config);
    $pool->init();
    $connection = $pool->borrow();
    $connectionId = (int) $connection->query('SELECT CONNECTION_ID()')->fetchColumn();
    ensure($pool->return($connection), 'Could not return connection before disconnect');
    $admin = new PDO($config['dsn'], $config['username'], $config['password'], $config['options']);
    $admin->exec('KILL CONNECTION ' . $connectionId);
    $done = new Channel(20);
    $errors = [];
    for ($worker = 0; $worker < 20; $worker++) {
        Coroutine::create(function () use ($pool, $done, &$errors) {
            try {
                $connection = $pool->borrow();
                ensure((int) $connection->query('SELECT 1')->fetchColumn() === 1, 'Query after disconnect failed');
                Coroutine::sleep(0.001);
                ensure($pool->return($connection), 'Return after disconnect failed');
            } catch (Throwable $e) {
                $errors[] = get_class($e) . ': ' . $e->getMessage();
            } finally {
                $done->push(true);
            }
        });
    }
    for ($worker = 0; $worker < 20; $worker++) {
        ensure($done->pop(10) === true, 'Worker did not finish after disconnect');
    }
    ensure(!$errors, implode("\n", $errors));
    ensure($pool->getConnectionCount() === 1 && $pool->getIdleCount() === 1, 'Pool did not recover after disconnect');
    $pool->close();
    echo "PASS concurrent recovery after server disconnect\n";
});
