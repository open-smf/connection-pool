<?php

spl_autoload_register(function ($class) {
    $prefix = 'Smf\\ConnectionPool\\';
    if (strncmp($class, $prefix, strlen($prefix)) === 0) {
        require __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});
