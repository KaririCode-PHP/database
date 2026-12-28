<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Unit;

use KaririCode\Database\Core\Query\CompositeExpression;
use KaririCode\Database\Core\Query\ExpressionBuilder;
use KaririCode\Database\Core\Query\WholePredicate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** Which predicates are safe beside an AND as they are, and which need parentheses. */
#[CoversClass(WholePredicate::class)]
#[CoversClass(CompositeExpression::class)]
#[CoversClass(ExpressionBuilder::class)]
final class WholePredicateTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function predicatesThatAreWhole(): iterable
    {
        yield 'one comparison' => ['a = 1'];
        yield 'an AND' => ['author = 1 AND b = 1'];
        yield 'an OR in parentheses' => ['(a = 1 OR b = 1)'];
        yield 'two groups' => ['(a = 1 OR b = 1) AND ((c = 1 XOR d = 1) AND e = 1)'];
        yield 'a function' => ["coalesce(a, b || 'or') = 'for'"];
        yield 'a subquery' => ['id IN (SELECT id FROM t WHERE a = 1 OR b = 1)'];
        yield 'names with the letters' => ['order_id = 1 AND x_or = 2 AND or_x = 3 AND or2 = 4 AND x2or = 5 AND color = :floor'];
        yield 'a name beyond ASCII' => ['valor = 1 AND çor = 2'];
        yield 'a quoted name' => ['"or" = 1 AND `a or b` = 2 AND "a""or" = 3 AND `a``or` = 4'];
        yield 'a text' => ["note = 'this OR that'"];
        yield 'a text with a quote' => ["note = 'it''s this OR that'"];
        yield 'a text with a parenthesis' => ["note = ':( OR :)'"];
        yield 'a text with the operator' => ["note = 'a || b'"];
        yield 'a backslash, and none of the words' => ["path LIKE 'C:\\\\%'"];
        yield 'a text with a comment, dollars and brackets' => ["note = '-- or /* or # or \$\$ or [or]'"];
        yield 'quotes of both kinds' => ['note = "it\'s OR" AND other = \'say "OR"\''];
        yield 'other operators' => ['price / 2 - 1 > :floor AND flags | 2 = 3'];
        yield 'nothing' => [''];
    }

    #[DataProvider('predicatesThatAreWhole')]
    #[Test]
    public function aPredicateThatIsWholeKeepsItsText(string $predicate): void
    {
        self::assertSame($predicate, WholePredicate::of($predicate));
    }

    /** @return iterable<string, array{string}> */
    public static function predicatesThatWouldComeApart(): iterable
    {
        yield 'OR' => ['a = 1 OR b = 1'];
        yield 'in small letters' => ['a = 1 or b = 1'];
        yield 'on lines of its own' => ["a = 1\nOR\n\tb = 1"];
        yield 'between groups' => ['(a = 1)OR(b = 1)'];
        yield 'after a text' => ["a = 'x'OR b = 1"];
        yield 'after a text with a parenthesis' => ["note = ':)' OR b = 1"];
        yield 'after a number' => ['a = 1OR b = 1'];
        yield 'after an AND' => ['a = 1 AND b = 1 OR c = 1'];
        yield 'XOR' => ['a = 1 XOR b = 1'];
        yield 'the OR of MySQL' => ['a = 1 || b = 1'];
    }

    #[DataProvider('predicatesThatWouldComeApart')]
    #[Group('fail-closed')]
    #[Test]
    public function aPredicateThatWouldComeApartGetsParentheses(string $predicate): void
    {
        self::assertSame("({$predicate})", WholePredicate::of($predicate));
    }

    /** @return iterable<string, array{string}> each hides an OR from a reader that does not know the dialect */
    public static function predicatesThatCannotBeRead(): iterable
    {
        yield 'a backslash and a parenthesis in a text' => ["a = E'\\' OR ' OR b = 'x' OR c = ':)'"];
        yield 'a backslash in a text and a quote in a comment' => ["a = E'it\\'s' OR b = 'x' OR /* ' */ c = 1"];
        yield 'a backslash in a string of MySQL' => ['a = "say \\"it" OR b = "x" OR /* " */ c = 1'];
        yield 'a text in dollars' => ["a = \$\$'\$\$ OR b = \$\$'\$\$"];
        yield 'a text in dollars in a group' => ["(a = \$\$'\$\$) OR (b = \$\$'\$\$)"];
        yield 'a name in brackets' => ["[it's] = 1 OR [it's not] = 1"];
        yield 'a name in brackets in a group' => ["([it's] = 1) OR ([it's not] = 1)"];
        yield 'a quote in a comment' => ["a = 1 /* ' */ OR b = 1 /* ' */"];
        yield 'a parenthesis in a comment' => ['(a = 1 /* ) */) OR (b = 1 /* ( */)'];
        yield 'a text without an end' => ["a = 1 OR b = 'x"];
        yield 'a group without an end' => ['a = (1 OR b = 1'];
    }

    #[DataProvider('predicatesThatCannotBeRead')]
    #[Group('fail-closed')]
    #[Test]
    public function aPredicateThatCannotBeReadGetsParentheses(string $predicate): void
    {
        self::assertSame("({$predicate})", WholePredicate::of($predicate));
    }

    /** PCRE gives up on a text that is too long or too deep for its limits; here every text is. */
    #[Group('fail-closed')]
    #[Test]
    public function aPredicateThatPcreGivesUpOnGetsParentheses(): void
    {
        $limit = ini_set('pcre.backtrack_limit', '1');

        try {
            self::assertSame('(author = (1))', WholePredicate::of('author = (1)'));
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limit);
        }

        self::assertSame('author = (1)', WholePredicate::of('author = (1)'));
    }

    /** @return iterable<string, array{string}> */
    public static function predicatesWithALineComment(): iterable
    {
        yield 'at the end' => ['a = 1 OR b = 1 -- either'];
        yield 'of MySQL' => ['a = 1 OR b = 1 # either'];
        yield 'with a quote in it' => ["a = 1 -- it's\nOR b = 1 -- it's"];
        yield 'of MySQL, with a quote in it' => ["a = 1 # it's\nOR b = 1 # it's"];
        yield 'with a parenthesis in it' => ["(a = 1 -- )\n) OR (b = 1 -- (\n)"];
        yield 'of MySQL, with a parenthesis in it' => ["(a = 1 # )\n) OR (b = 1 # (\n)"];
    }

    #[DataProvider('predicatesWithALineComment')]
    #[Group('fail-closed')]
    #[Test]
    public function theParenthesisIsNotInTheComment(string $predicate): void
    {
        self::assertSame("({$predicate}\n)", WholePredicate::of($predicate));
    }

    /** The server refuses the text as it is, and would not with parentheses around it. */
    #[Group('fail-closed')]
    #[Test]
    public function aPredicateThatClosesMoreThanItOpensIsNotRepaired(): void
    {
        foreach (['a = 1) OR (b = 1', "note = '(' OR a = 1) OR (b = 1"] as $predicate) {
            self::assertSame($predicate, WholePredicate::of($predicate));
        }
    }

    #[Group('fail-closed')]
    #[Test]
    public function aGroupKeepsEachOfItsPartsWhole(): void
    {
        $expression = new ExpressionBuilder();

        self::assertSame('(tenant = 1 AND (a = 1 OR b = 1))', (string) $expression->and('tenant = 1', 'a = 1 OR b = 1'));
        self::assertSame('(tenant = 1 AND (a = 1 OR b = 1))', (string) CompositeExpression::and('tenant = 1', $expression->or('a = 1 OR b = 1')));
        self::assertSame('(tenant = 1 AND (a = 1 OR b = 1))', (string) CompositeExpression::and('tenant = 1', $expression->or('a = 1', 'b = 1')));
        self::assertSame('a = 1 OR b = 1', (string) $expression->or('a = 1 OR b = 1'));
    }
}
