<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Unit;

use KaririCode\Database\Core\Query\ExpressionBuilder;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** The NULL conditions carry names that do not ask a question (Specification 4.8.1 §18, E-089; ADR-017). */
final class ExpressionBuilderTest extends TestCase
{
    #[Test]
    public function theNullConditionsWriteTheirPredicates(): void
    {
        $expression = new ExpressionBuilder();

        self::assertSame('deleted_at IS NULL', $expression->nullCondition('deleted_at'));
        self::assertSame('deleted_at IS NOT NULL', $expression->notNullCondition('deleted_at'));
    }

    #[Test]
    public function theDeprecatedQuestionsWriteTheSamePredicates(): void
    {
        $expression = new ExpressionBuilder();

        self::assertSame($expression->nullCondition('c'), $expression->isNull('c'));
        self::assertSame($expression->notNullCondition('c'), $expression->isNotNull('c'));
    }
}
