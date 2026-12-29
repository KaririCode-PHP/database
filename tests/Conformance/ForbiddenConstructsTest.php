<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Conformance;

use KaririCode\Database\Tests\Support\SourceFiles;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the ASVS map of SECURITY.md says the package does not do, read from
 * the syntax tree of src/: run code, commands or formats built from data,
 * unserialize, hash with anything but SHA-256, print, or compare loosely.
 */
#[CoversNothing]
#[Group('fail-closed')]
final class ForbiddenConstructsTest extends TestCase
{
    /** V1.2.5, V1.3.2, V1.5.2, V11.4.1 and V13.4.2: commands, code, object graphs, weak or own cryptography and debug output. */
    private const array FUNCTIONS = [
        'exec', 'shell_exec', 'system', 'passthru', 'popen', 'proc_open', 'pcntl_exec',
        'create_function', 'assert', 'extract', 'dl', 'unserialize',
        'md5', 'sha1', 'crc32', 'mt_rand', 'rand', 'uniqid', 'openssl_encrypt', 'openssl_decrypt',
        'var_dump', 'print_r', 'var_export', 'debug_print_backtrace', 'phpinfo', 'error_log',
    ];

    /** V1.3.10: their first argument is a format. */
    private const array FORMATS = ['sprintf', 'vsprintf', 'printf', 'fprintf', 'vprintf'];

    #[Test]
    public function theSourceRunsNoCodeOrCommandAndPrintsNothing(): void
    {
        $found = [];

        foreach (self::calls(self::FUNCTIONS) as [$place, $name]) {
            $found[] = "{$place} {$name}";
        }

        foreach ([Node\Expr\Eval_::class, Node\Expr\Include_::class, Node\Expr\ShellExec::class, Node\Expr\Print_::class, Node\Stmt\Echo_::class] as $construct) {
            foreach (self::nodes($construct) as [$place, $node]) {
                $found[] = "{$place} {$node->getType()}";
            }
        }

        self::assertSame([], $found);
    }

    #[Test]
    public function formatsAreConstants(): void
    {
        $found = [];

        foreach (self::calls(self::FORMATS) as [$place, $name, $arguments]) {
            if (!$arguments[0]->value instanceof Node\Scalar\String_) {
                $found[] = "{$place} {$name}";
            }
        }

        self::assertSame([], $found);
    }

    /** V11.4.1. */
    #[Test]
    public function theOnlyHashIsSha256(): void
    {
        $algorithms = [];

        foreach (self::calls(['hash', 'hash_hmac', 'hash_file', 'hash_init']) as [, , $arguments]) {
            $algorithms[] = $arguments[0]->value instanceof Node\Scalar\String_ ? $arguments[0]->value->value : 'not a constant';
        }

        self::assertSame(['sha256'], array_values(array_unique($algorithms)));
    }

    /** V15.3.5: "==" takes '0' for false and '1e3' for '1000'. */
    #[Test]
    public function comparisonsAreStrict(): void
    {
        $found = [];

        foreach ([Node\Expr\BinaryOp\Equal::class, Node\Expr\BinaryOp\NotEqual::class, Node\Stmt\Switch_::class] as $comparison) {
            foreach (self::nodes($comparison) as [$place, $node]) {
                $found[] = "{$place} {$node->getType()}";
            }
        }

        foreach (self::calls(['in_array', 'array_search']) as [$place, $name, $arguments]) {
            if (count($arguments) < 3) {
                $found[] = "{$place} {$name} without strict";
            }
        }

        self::assertSame([], $found);
    }

    /**
     * @param list<string> $functions
     * @return list<array{string, string, list<Node\Arg>}> the place, the function and its arguments
     */
    private static function calls(array $functions): array
    {
        $calls = [];

        foreach (self::nodes(Node\Expr\FuncCall::class) as [$place, $call]) {
            if ($call->name instanceof Node\Name && in_array($call->name->toLowerString(), $functions, true)) {
                $calls[] = [$place, $call->name->toLowerString(), array_values($call->getArgs())];
            }
        }

        return $calls;
    }

    /**
     * @template T of Node
     * @param class-string<T> $type
     * @return list<array{string, T}> the place and the node
     */
    private static function nodes(string $type): array
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $found = [];

        foreach (SourceFiles::php('src') as $file) {
            foreach ((new NodeFinder())->findInstanceOf($parser->parse(SourceFiles::read($file)) ?? [], $type) as $node) {
                $found[] = [basename($file) . ':' . $node->getStartLine(), $node];
            }
        }

        return $found;
    }
}
