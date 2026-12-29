<?php

declare(strict_types=1);

/* Another process that connects to the DSN in KC_DSN, for TlsServerTest, and says whether the session opened. */

use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\DsnParser;
use KaririCode\Database\Exception\DatabaseException;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

try {
    (new ConnectionFactory())->createConnection((new DsnParser())->parse((string) getenv('KC_DSN')));
    echo 'open';
} catch (DatabaseException $e) {
    echo "refused {$e->getCode()}";
}
