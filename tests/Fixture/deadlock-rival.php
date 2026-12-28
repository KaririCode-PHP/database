<?php

declare(strict_types=1);

/*
 * The other session of a deadlock, for MySqlServerTest: it takes row 2 of
 * kc_parent, says so and waits for row 1, which the test holds. It has
 * written more rows than the test, so InnoDB picks the test as the victim.
 */

use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\DsnParser;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$connection = (new ConnectionFactory())->createConnection((new DsnParser())->parse((string) getenv('KARIRICODE_DATABASE_MYSQL_URL')));
$connection->beginTransaction();
$connection->executeStatement("UPDATE kc_parent SET note = 'rival' WHERE id = 2");
$connection->createQueryBuilder()->insert('kc_parent')->bulkValues(array_map(static fn(int $n): array => ['code' => "rival {$n}"], range(1, 20)))->executeStatement();
echo "ready\n";
$connection->executeStatement("UPDATE kc_parent SET note = 'rival' WHERE id = 1");
$connection->rollBack();
