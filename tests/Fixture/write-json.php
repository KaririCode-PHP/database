<?php

declare(strict_types=1);

/* A process of its own, for TypeConversionTest: a function is disabled when PHP starts. */

use KaririCode\Database\Core\Platform\SqlitePlatform;
use KaririCode\Database\Core\Type\JsonType;
use KaririCode\Database\ValueObject\PlatformVersion;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

echo (new JsonType())->convertToDatabaseValue(['amount' => 1234567890123.45], new SqlitePlatform(new PlatformVersion('sqlite', 3, 45)));
