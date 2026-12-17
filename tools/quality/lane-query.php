<?php

declare(strict_types=1);

/*
 * The workload of the lane database-query, for kcode perf:cachegrind
 * (Specification 4.8.1 §13.4, E-078): an application queries its database for
 * the requests it serves, so the path from executeQuery() to a fetched row is
 * on the request path. Devkit passes the number of passes in $argv[1] and
 * counts the instructions of one steady pass. A pass runs 200 parameterized
 * SELECTs against an in-memory SQLite table of 100 rows through the whole
 * connection stack and reads every row (E-094); a run whose total differs
 * from the expected one fails (ADR-017). SQLite's own instructions are counted
 * too: the lane gates the stack and the engine together.
 */

use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\ValueObject\ConnectionParams;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// The cycle collector runs when its root buffer fills, at sizes unrelated to the
// connection, and would move a count from one run to the next (§13.4).
gc_disable();

const LANE_ROWS = 100;
const LANE_QUERIES = 200;

$passes = (int) ($argv[1] ?? 1);

$connection = new ConnectionFactory()->createConnection(new ConnectionParams(driver: 'pdo_sqlite', database: ':memory:'));
$connection->executeStatement('CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT NOT NULL, price INTEGER NOT NULL)');
for ($id = 1; $id <= LANE_ROWS; ++$id) {
    $connection->insert('products', ['id' => $id, 'name' => sprintf('Product %03d', $id), 'price' => $id * 10]);
}

$total = 0;
for ($pass = 0; $pass < $passes; ++$pass) {
    for ($query = 0; $query < LANE_QUERIES; ++$query) {
        $row = $connection->executeQuery('SELECT id, name, price FROM products WHERE id = ?', [$query % LANE_ROWS + 1])->fetchAssociative();
        $total += is_array($row) && is_int($row['price']) ? $row['price'] : 0;
    }
}

// Each pass reads ids 1 to 100 twice: 2 × 10 × (1 + … + 100) = 101,000.
if ($total !== $passes * 101_000) {
    fwrite(STDERR, sprintf("The lane read a total of %d in %d passes.\n", $total, $passes));
    exit(1);
}
