<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Support;

/** Settings of php.ini for the length of one operation. */
final class PhpSettings
{
    /**
     * @template T
     *
     * @param array<string, string> $settings
     * @param \Closure(): T $operation
     *
     * @return T
     */
    public static function during(array $settings, \Closure $operation): mixed
    {
        $former = [];
        foreach ($settings as $name => $value) {
            $former[$name] = (string) ini_set($name, $value);
        }

        try {
            return $operation();
        } finally {
            foreach ($former as $name => $value) {
                ini_set($name, $value);
            }
        }
    }
}
