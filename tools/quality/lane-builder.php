<?php

declare(strict_types=1);

/*
 * The workload of the lane database-builder, for kcode perf:cachegrind
 * (Specification 4.8.1 §13.4, E-078): an application that builds its queries
 * with the query builder does so for the requests it serves, so building a
 * statement is on the request path. Devkit passes the number of passes in
 * $argv[1] and counts the instructions of one steady pass. A pass builds 500
 * SELECTs with a join, three conditions, two named parameters, an order and a
 * limit, and writes their SQL; it reads the length of every statement (E-094),
 * and a run whose total differs from the expected one fails (ADR-017).
 */

use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\ValueObject\ConnectionParams;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// The cycle collector runs when its root buffer fills, at sizes unrelated to the
// builder, and would move a count from one run to the next (§13.4).
gc_disable();

const LANE_BUILDS = 500;

$passes = (int) ($argv[1] ?? 1);

$connection = new ConnectionFactory()->createConnection(new ConnectionParams(driver: 'pdo_sqlite', database: ':memory:'));

$length = 0;
for ($pass = 0; $pass < $passes; ++$pass) {
    for ($build = 0; $build < LANE_BUILDS; ++$build) {
        $builder = $connection->createQueryBuilder();
        $builder->select('o.id', 'o.total', 'c.name')
            ->from('orders', 'o')
            ->leftJoin('o', 'customers', 'c', 'c.id = o.customer_id')
            ->where('o.status = ' . $builder->createNamedParameter('paid'))
            ->andWhere('o.total > ' . $builder->createNamedParameter(100))
            ->andWhere('c.deleted_at IS NULL')
            ->orderBy('o.created_at', 'DESC')
            ->setMaxResults(20);
        $length += strlen($builder->sql());
    }
}

$expected = strlen((function () use ($connection): string {
    $builder = $connection->createQueryBuilder();

    return $builder->select('o.id', 'o.total', 'c.name')
        ->from('orders', 'o')
        ->leftJoin('o', 'customers', 'c', 'c.id = o.customer_id')
        ->where('o.status = ' . $builder->createNamedParameter('paid'))
        ->andWhere('o.total > ' . $builder->createNamedParameter(100))
        ->andWhere('c.deleted_at IS NULL')
        ->orderBy('o.created_at', 'DESC')
        ->setMaxResults(20)
        ->sql();
})());

if ($expected < 100 || $length !== $passes * LANE_BUILDS * $expected) {
    fwrite(STDERR, sprintf("The lane wrote %d characters in %d passes.\n", $length, $passes));
    exit(1);
}
