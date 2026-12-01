<?php

use PHPUnit\Framework\TestCase;
use Smf\ConnectionPool\Connectors\PDOConnector;

class PDOConnectorTest extends TestCase
{
    public function testSqliteConnectionAndValidation(): void
    {
        if (!extension_loaded('pdo_sqlite')) { self::markTestSkipped('pdo_sqlite is required.'); }
        $connector = new PDOConnector();
        $connection = $connector->connect(['dsn' => 'sqlite::memory:']);
        self::assertTrue($connector->validate($connection));
        self::assertFalse($connector->validate(new stdClass()));
        self::assertFalse($connector->isConnected($connection));
        $connector->reset($connection, []);
        $connector->disconnect($connection);
    }

    public function testConnectionFailureIsWrapped(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to connect the requested database:');
        (new PDOConnector())->connect(['dsn' => 'missing-driver:']);
    }

    public function testIsConnectedReturnsAttributeAndHandlesExceptions(): void
    {
        $connector = new PDOConnector();
        $pdo = $this->createMock(PDO::class);
        $pdo->method('getAttribute')->willReturn('server');
        self::assertTrue($connector->isConnected($pdo));
        $broken = $this->createMock(PDO::class);
        $broken->method('getAttribute')->willThrowException(new RuntimeException('broken'));
        self::assertFalse($connector->isConnected($broken));
    }
}
