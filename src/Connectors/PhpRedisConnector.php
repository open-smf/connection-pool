<?php

namespace Smf\ConnectionPool\Connectors;

class PhpRedisConnector implements ConnectorInterface
{
    public function connect(array $config)
    {
        $connection = new \Redis();
        $ret = $connection->connect($config['host'], $config['port'], $config['timeout'] ?? 10);
        if ($ret === false) {
            throw new \RuntimeException(sprintf('Failed to connect Redis server: %s', $connection->getLastError()));
        }
        if (isset($config['password'])) {
            $config['password'] = (string)$config['password'];
            if ($config['password'] !== '') {
                if ($connection->auth($config['password']) === false) {
                    $connection->close();
                    throw new \RuntimeException('Failed to authenticate Redis connection.');
                }
            }
        }
        if (isset($config['database'])) {
            if ($connection->select($config['database']) === false) {
                $connection->close();
                throw new \RuntimeException('Failed to select Redis database.');
            }
        }
        foreach ($config['options'] ?? [] as $key => $value) {
            $connection->setOption($key, $value);
        }
        return $connection;
    }

    public function disconnect($connection)
    {
        /**@var \Redis $connection */
        $connection->close();
    }

    public function isConnected($connection): bool
    {
        /**@var \Redis $connection */
        return $connection->isConnected();
    }

    public function reset($connection, array $config)
    {
        /**@var \Redis $connection */
        if (isset($config['database'])) {
            if ($connection->select($config['database']) === false) {
                throw new \RuntimeException('Failed to select Redis database.');
            }
        }
    }

    public function validate($connection): bool
    {
        return $connection instanceof \Redis;
    }
}