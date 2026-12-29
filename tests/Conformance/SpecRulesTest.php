<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Conformance;

use KaririCode\Database\Tests\Support\SourceFiles;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** Spec V4.3.3 §12, §16, §18, §28 and §31, and the section markers of 72 columns. */
final class SpecRulesTest extends TestCase
{
    #[Test]
    public function typesFollowTheNamingAndStateRules(): void
    {
        $violations = [];
        foreach ($this->classes() as $class) {
            $violations = [...$violations, ...self::typeViolations(new \ReflectionClass($class))];
        }
        self::assertSame([], $violations);
    }

    /**
     * §28: a call with three or more arguments names all of them, whether
     * it builds an object or calls a method (the check tools/complexity.php
     * ran before kcode complexity took the §13 budgets).
     */
    #[Test]
    public function callsWithThreeOrMoreArgumentsNameThem(): void
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $finder = new NodeFinder();
        $positional = [];

        foreach ($this->files() as $file) {
            $ast = $parser->parse(SourceFiles::read($file)) ?? [];
            $calls = [
                ...$finder->findInstanceOf($ast, Node\Expr\New_::class),
                ...$finder->findInstanceOf($ast, Node\Expr\MethodCall::class),
                ...$finder->findInstanceOf($ast, Node\Expr\StaticCall::class),
                ...$finder->findInstanceOf($ast, Node\Expr\NullsafeMethodCall::class),
            ];

            foreach ($calls as $call) {
                if ($call->isFirstClassCallable()) {
                    continue;
                }

                $args = array_filter($call->getArgs(), static fn(Node\Arg $arg): bool => !$arg->unpack);
                $unnamed = array_filter($args, static fn(Node\Arg $arg): bool => $arg->name === null);

                if (count($args) >= 3 && $unnamed !== []) {
                    $positional[] = basename($file) . ':' . $call->getStartLine();
                }
            }
        }

        self::assertSame([], $positional);
    }

    #[Test]
    public function noDuckTypingAndMarkersHave72Columns(): void
    {
        $bad = [];
        foreach ($this->files() as $file) {
            foreach (explode("\n", SourceFiles::read($file)) as $n => $line) {
                if (str_contains($line, 'method_exists(')) {
                    $bad[] = basename($file) . ':' . ($n + 1) . ' method_exists';
                }
                $t = trim($line);
                if (str_starts_with($t, '// ──') && mb_strlen($t) !== 72) {
                    $bad[] = basename($file) . ':' . ($n + 1) . ' marcador ' . mb_strlen($t);
                }
            }
        }
        self::assertSame([], $bad);
    }

    /**
     * §17: each type states its domain role (C1), preconditions and
     * thread-safety (C2), side effects (C3), an example (C4) and references
     * with a link (C5), without authorship tags.
     */
    #[Test]
    public function docblocksMeetTheFiveCriteria(): void
    {
        $markers = [
            'preconditions (C2)' => 'Preconditions',
            'thread-safety (C2)' => 'Thread-safety:',
            'side effects (C3)' => 'Side effects:',
            'example (C4)' => 'Example',
            'references (C5)' => 'References:',
            'link (C5)' => '@see https://',
        ];
        $missing = [];

        foreach ($this->classes() as $class) {
            $type = new \ReflectionClass($class);
            $docblock = (string) $type->getDocComment();

            foreach ($markers as $criterion => $marker) {
                if (!str_contains($docblock, $marker)) {
                    $missing[] = $type->getShortName() . ': ' . $criterion;
                }
            }

            if (preg_match('/@(?:package|author|license|copyright|version)\b/', $docblock) === 1) {
                $missing[] = $type->getShortName() . ': authorship tag';
            }

            if (preg_match('/\A\/\*\*\s+\*\s+Represents\b/', $docblock) === 1) {
                $missing[] = $type->getShortName() . ': C1 states the domain role, not "Represents"';
            }
        }

        self::assertSame([], $missing);
        self::assertCount(100, $this->classes(), 'every source file declares one loadable type');
    }

    /** @return list<class-string> */
    private function classes(): array
    {
        return array_values(array_filter(array_map(SourceFiles::typeOf(...), $this->files())));
    }

    /**
     * @param \ReflectionClass<object> $ref
     *
     * @return list<string>
     */
    private static function typeViolations(\ReflectionClass $ref): array
    {
        $short = $ref->getShortName();
        $violations = [];
        if (preg_match('/(Manager|Helper|Util|Interface)$/', $short)) {
            $violations[] = "nome: {$short}";
        }
        if (!$ref->isInterface() && !$ref->isAbstract() && !$ref->isEnum() && !$ref->isTrait() && !$ref->isFinal()) {
            $violations[] = "not final: {$short}";
        }
        foreach ($ref->getProperties() as $p) {
            if ($p->isStatic() && $p->getDeclaringClass()->getName() === $ref->getName()) {
                $violations[] = "estatica: {$short}::\${$p->getName()}";
            }
        }
        foreach ($ref->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
            if ($m->getDeclaringClass()->getName() === $ref->getName() && $m->getNumberOfParameters() === 0 && preg_match('/^(get|set)[A-Z]/', $m->getName())) {
                $violations[] = "acessor: {$short}::{$m->getName()}()";
            }
        }

        return $violations;
    }

    /** @return list<string> */
    private function files(): array
    {
        return SourceFiles::php('src');
    }
}
