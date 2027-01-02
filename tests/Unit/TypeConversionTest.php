<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Unit;

use KaririCode\Database\Contract\Platform;
use KaririCode\Database\Core\Platform\MySqlPlatform;
use KaririCode\Database\Core\Platform\PostgreSqlPlatform;
use KaririCode\Database\Core\Type\BigIntType;
use KaririCode\Database\Core\Type\BooleanType;
use KaririCode\Database\Core\Type\DateIntervalType;
use KaririCode\Database\Core\Type\DateTimeText;
use KaririCode\Database\Core\Type\DateTimeType;
use KaririCode\Database\Core\Type\DateTimeTzType;
use KaririCode\Database\Core\Type\DateType;
use KaririCode\Database\Core\Type\DecimalType;
use KaririCode\Database\Core\Type\FloatType;
use KaririCode\Database\Core\Type\IntegerType;
use KaririCode\Database\Core\Type\JsonType;
use KaririCode\Database\Core\Type\ScalarValue;
use KaririCode\Database\Core\Type\TimeType;
use KaririCode\Database\Core\Type\TypeRegistry;
use KaririCode\Database\Exception\UnreadableValueException;
use KaririCode\Database\Exception\UnwritableValueException;
use KaririCode\Database\Tests\Support\PhpSettings;
use KaririCode\Database\ValueObject\PlatformVersion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** A text that is no value of its type is refused, and the message does not repeat it; what a server writes is read. */
#[CoversClass(DateTimeText::class)]
#[CoversClass(DateType::class)]
#[CoversClass(DateTimeType::class)]
#[CoversClass(DateTimeTzType::class)]
#[CoversClass(TimeType::class)]
#[CoversClass(DateIntervalType::class)]
#[CoversClass(JsonType::class)]
#[CoversClass(BigIntType::class)]
#[CoversClass(DecimalType::class)]
#[CoversClass(FloatType::class)]
#[CoversClass(IntegerType::class)]
#[CoversClass(BooleanType::class)]
#[CoversClass(ScalarValue::class)]
final class TypeConversionTest extends TestCase
{
    private const string FORMAT = 'x-m-d H:i:s.u P';

    private string $zone;

    protected function setUp(): void
    {
        $this->zone = date_default_timezone_get();
        date_default_timezone_set('America/Sao_Paulo');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->zone);
    }

    #[Test]
    public function validValuesConvert(): void
    {
        self::assertSame(42, self::read('integer', '42'));
        self::assertSame(2.5, self::read('float', '2.5'));
        self::assertSame(['a' => [1]], self::read('json', '{"a":[1]}'));
        self::assertSame('{"a":["ç"]}', (new TypeRegistry())->get('json')->convertToDatabaseValue(['a' => ['ç']], self::platform()));
        self::assertNull(self::read('integer', null));
    }

    /** @return iterable<string, array{string, string, string}> type, text and what is read, in the zone of PHP unless the text has one */
    public static function moments(): iterable
    {
        yield 'date' => ['date', '2026-11-27', '2026-11-27 00:00:00.000000 -03:00'];
        yield 'date with a time' => ['date', '2026-11-27 10:11:12', '2026-11-27 10:11:12.000000 -03:00'];
        yield 'date with a time and an offset' => ['date', '2026-11-27 10:11:12+00:00', '2026-11-27 10:11:12.000000 +00:00'];
        yield 'date before the era' => ['date', '0044-03-15 BC', '-0043-03-15 00:00:00.000000 -03:06'];
        yield 'date after the year 9999' => ['date', '12026-11-27', '+12026-11-27 00:00:00.000000 -03:00'];
        yield 'leap day' => ['date', '2028-02-29', '2028-02-29 00:00:00.000000 -03:00'];
        yield 'datetime' => ['datetime', '2026-11-27 10:11:12', '2026-11-27 10:11:12.000000 -03:00'];
        yield 'datetime with a fraction' => ['datetime', '2026-11-27 10:11:12.5', '2026-11-27 10:11:12.500000 -03:00'];
        yield 'datetime with nine digits' => ['datetime', '2026-11-27 10:11:12.123456789', '2026-11-27 10:11:12.123456 -03:00'];
        yield 'datetime with a T' => ['datetime', '2026-11-27T10:11:12', '2026-11-27 10:11:12.000000 -03:00'];
        yield 'datetime without seconds' => ['datetime', '2026-11-27 10:11', '2026-11-27 10:11:00.000000 -03:00'];
        yield 'datetime without a time' => ['datetime', '2026-11-27', '2026-11-27 00:00:00.000000 -03:00'];
        yield 'datetime with an offset' => ['datetime', '2026-11-27 10:11:12+05:30', '2026-11-27 10:11:12.000000 +05:30'];
        yield 'instant' => ['datetimetz', '2026-11-27 10:11:12+02:00', '2026-11-27 10:11:12.000000 +02:00'];
        yield 'instant with hours only' => ['datetimetz', '2026-11-27 10:11:12.25+02', '2026-11-27 10:11:12.250000 +02:00'];
        yield 'instant with a Z' => ['datetimetz', '2026-11-27T10:11:12.250Z', '2026-11-27 10:11:12.250000 +00:00'];
        yield 'instant with a space' => ['datetimetz', '2026-11-27 10:11:12 -03:00', '2026-11-27 10:11:12.000000 -03:00'];
        yield 'instant before the era' => ['datetimetz', '1800-01-01 00:00:00+00 BC', '-1799-01-01 00:00:00.000000 +00:00'];
        yield 'instant in the local time of a place' => ['datetimetz', '1799-12-31 20:53:32-03:06:28', '1799-12-31 20:53:32.000000 -03:06'];
        yield 'what PHP writes before our era' => ['date', '-0043-03-15', '-0043-03-15 00:00:00.000000 -03:06'];
        yield 'time' => ['time', '10:11:12', '1970-01-01 10:11:12.000000 -03:00'];
        yield 'time with a fraction' => ['time', '10:11:12.5', '1970-01-01 10:11:12.500000 -03:00'];
        yield 'time with an offset' => ['time', '10:11:12+05:30', '1970-01-01 10:11:12.000000 +05:30'];
        yield 'the last time of a day' => ['time', '24:00:00', '1970-01-02 00:00:00.000000 -03:00'];
    }

    #[DataProvider('moments')]
    #[Test]
    public function aMomentIsReadAsItIsWritten(string $type, string $text, string $expected): void
    {
        $read = self::read($type, $text);

        self::assertInstanceOf(\DateTimeImmutable::class, $read);
        self::assertSame($expected, $read->format(self::FORMAT));
    }

    /** MySQL keeps no offset, so the type writes UTC there and reads UTC, with a fraction too. */
    #[Test]
    public function anInstantOfMySqlIsInUtc(): void
    {
        $platform = new MySqlPlatform(new PlatformVersion('mysql', 8));

        foreach (['2026-11-27 10:11:12' => '.000000', '2026-11-27 10:11:12.5' => '.500000'] as $text => $fraction) {
            $read = self::read('datetimetz', $text, $platform);
            self::assertInstanceOf(\DateTimeImmutable::class, $read);
            self::assertSame("2026-11-27 10:11:12{$fraction} +00:00", $read->format(self::FORMAT));
        }
    }

    /** @return iterable<string, array{\DateInterval, string}> */
    public static function intervals(): iterable
    {
        $relative = \DateInterval::createFromDateString(...);
        $inverted = new \DateInterval('P1DT2H');
        $twice = $relative('-1 day +2 hours');
        $inverted->invert = $twice->invert = 1;

        yield 'every part' => [new \DateInterval('P1Y2M3DT4H5M6S'), 'P1Y2M3DT4H5M6S'];
        yield 'nothing' => [new \DateInterval('PT0S'), 'P0Y0M0DT0H0M0S'];
        yield 'a day back' => [$relative('-1 day'), 'P0Y0M-1DT0H0M0S'];
        yield 'as many hours back' => [$relative('-24 hours'), 'P0Y0M0DT-24H0M0S'];
        yield 'a month on, three days and two hours back' => [$relative('1 month -3 days -2 hours'), 'P0Y1M-3DT-2H0M0S'];
        yield 'every part back' => [$relative('-1 year -2 months -3 days -4 hours -5 minutes -6 seconds'), 'P-1Y-2M-3DT-4H-5M-6S'];
        yield 'inverted' => [$inverted, '-P0Y0M1DT2H0M0S'];
        yield 'inverted, with a day back' => [$twice, '-P0Y0M-1DT2H0M0S'];
        yield 'more than twelve digits' => [$relative('-1000000000000 seconds'), 'P0Y0M0DT0H0M-1000000000000S'];
    }

    /** On a day of 23 hours a day back is not 24 hours back. */
    #[DataProvider('intervals')]
    #[Test]
    public function anIntervalComesBackAsItWasWritten(\DateInterval $interval, string $text): void
    {
        self::assertSame($text, (new TypeRegistry())->get('dateinterval')->convertToDatabaseValue($interval, self::platform()));

        $read = self::read('dateinterval', $text);
        $moment = new \DateTimeImmutable('2026-03-08 12:00:00', new \DateTimeZone('America/New_York'));
        self::assertInstanceOf(\DateInterval::class, $read);
        self::assertSame($interval->format('%R %y %m %d %h %i %s %F %a'), $read->format('%R %y %m %d %h %i %s %F %a'));
        self::assertSame($moment->add($interval)->format(self::FORMAT), $moment->add($read)->format(self::FORMAT));
        self::assertSame($moment->sub($interval)->format(self::FORMAT), $moment->sub($read)->format(self::FORMAT));
    }

    /** What a text column may hold besides the text of the type. */
    #[TestWith(['P1D', '+ 0 0 1 0 0 0'])]
    #[TestWith(['-P1D', '- 0 0 1 0 0 0'])]
    #[TestWith(['PT90M', '+ 0 0 0 0 90 0'])]
    #[TestWith(['P2W', '+ 0 0 14 0 0 0'])]
    #[TestWith(['P01Y02M03DT04H05M06S', '+ 1 2 3 4 5 6'])]
    #[TestWith(['P0001-02-03T04:05:06', '+ 1 2 3 4 5 6'])]
    #[Test]
    public function aDurationThatPhpReadsIsReadToo(string $text, string $parts): void
    {
        $read = self::read('dateinterval', $text);

        self::assertInstanceOf(\DateInterval::class, $read);
        self::assertSame($parts, $read->format('%R %y %m %d %h %i %s'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function textsThatAreNoValue(): iterable
    {
        foreach (['date', 'datetime', 'datetimetz', 'time', 'dateinterval', 'json', 'integer', 'smallint', 'float', 'decimal', 'bigint', 'boolean'] as $type) {
            yield "{$type}: words" => [$type, 's3cr3t'];
        }

        foreach (['date', 'datetime', 'datetimetz'] as $type) {
            yield "{$type}: a zero date" => [$type, '0000-00-00'];
            yield "{$type}: a zero date and time" => [$type, '0000-00-00 00:00:00'];
            yield "{$type}: a month without a day" => [$type, '2026-11-00'];
            yield "{$type}: a day that does not exist" => [$type, '2026-02-31'];
            yield "{$type}: a month that does not exist" => [$type, '2026-13-01 10:11:12'];
            yield "{$type}: an hour that does not exist" => [$type, '2026-11-27 25:00:00'];
            yield "{$type}: a second that does not exist" => [$type, '2026-11-27 10:11:60'];
            yield "{$type}: free text" => [$type, 'tomorrow'];
            yield "{$type}: a day without its year" => [$type, '27 November'];
            yield "{$type}: a day that does not exist, with slashes" => [$type, '2026/02/31'];
            yield "{$type}: no end" => [$type, 'infinity'];
            yield "{$type}: only a time" => [$type, '10:11:12'];
            yield "{$type}: an offset that does not exist" => [$type, '2026-11-27 10:11:12+99:99'];
            // PHP reads each of these, some as another day than the one that was meant.
            yield "{$type}: a day before a month, or after it" => [$type, '01/02/2026'];
            yield "{$type}: a weekday that is not that of the day" => [$type, 'Sat, 27 Nov 2026'];
            yield "{$type}: without separators" => [$type, '20261127'];
            yield "{$type}: with slashes" => [$type, '2026/11/27'];
            yield "{$type}: a month and a day of one digit" => [$type, '2026-1-5'];
            yield "{$type}: the seconds since 1970" => [$type, '@1764238272'];
            yield "{$type}: a zone by name" => [$type, '2026-11-27 10:11:12 UTC'];
            yield "{$type}: a line break after it" => [$type, "2026-11-27\n"];
            yield "{$type}: the DateStyle Postgres" => [$type, 'Fri Nov 27 10:11:12 2026 UTC'];
            yield "{$type}: the DateStyle German" => [$type, '27.11.2026 10:11:12'];
        }

        foreach (['10:11:12 AM', '9:05 pm', '2026-11-27 10:11:12', '25:61:61', '24:00:01', '24:00:00.5', '-01:02:03', '838:59:59', 'now', '10', '2026-11-27'] as $text) {
            yield "time: {$text}" => ['time', $text];
        }

        yield 'dateinterval: the style of PostgreSQL' => ['dateinterval', '1 day 02:00:00'];
        yield 'dateinterval: only a sign' => ['dateinterval', '-'];
        yield 'dateinterval: a sign without its number' => ['dateinterval', 'P0Y0M-DT0H0M0S'];
        yield 'dateinterval: two signs' => ['dateinterval', 'P0Y0M--1DT0H0M0S'];
        yield 'dateinterval: more than an int holds' => ['dateinterval', 'P0Y0M0DT0H0M9223372036854775808S'];
        yield 'dateinterval: less than an int holds' => ['dateinterval', 'P-9223372036854775809Y0M0DT0H0M0S'];
        yield 'json: cut short' => ['json', '{"card":'];
        yield 'json: not UTF-8' => ['json', "\"\xff\""];
        yield 'float: more than a float holds' => ['float', '1e999'];
        yield 'float: less than a float holds' => ['float', '-1e999'];
        yield 'decimal: a comma' => ['decimal', '12,50'];
        yield 'decimal: nothing' => ['decimal', ''];
        yield 'decimal: hexadecimal' => ['decimal', '0x1A'];
        yield 'bigint: nothing' => ['bigint', ''];
        yield 'bigint: no number' => ['bigint', 'NaN'];
        yield 'boolean: another word' => ['boolean', 'maybe'];
    }

    #[DataProvider('textsThatAreNoValue')]
    #[Group('fail-closed')]
    #[Test]
    public function aTextThatIsNoValueOfItsTypeIsRefused(string $type, string $text): void
    {
        try {
            self::read($type, $text);
            self::fail('the text was read');
        } catch (UnreadableValueException $e) {
            self::assertSame(['string', $type], [$e->phpType, $e->dbType]);
            self::assertSame("[DB_6120] Cannot read a value of type string as the type {$type}.", $e->getMessage());
            self::assertNull($e->getPrevious(), 'the exception of PHP repeats the text');
        }
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function valuesThatCannotBeWritten(): iterable
    {
        yield 'bigint' => ['bigint', 's3cr3t'];
        yield 'decimal' => ['decimal', 's3cr3t'];
        yield 'float' => ['float', '1e999'];
        yield 'json that is not UTF-8' => ['json', ["s3cr3t\xff"]];
        yield 'json without an end' => ['json', INF];
    }

    #[DataProvider('valuesThatCannotBeWritten')]
    #[Group('fail-closed')]
    #[Test]
    public function AValueThatIsNoneOfItsTypeIsNotWritten(string $type, mixed $value): void
    {
        try {
            (new TypeRegistry())->get($type)->convertToDatabaseValue($value, self::platform());
            self::fail('the value was written');
        } catch (UnwritableValueException $e) {
            self::assertSame([get_debug_type($value), $type], [$e->phpType, $e->dbType]);
            self::assertStringNotContainsString('s3cr3t', $e->getMessage());
        }
    }

    /** @return iterable<string, array{string, mixed, string}> type, value, and the PHP type that the refusal names */
    public static function valuesThatAreNoMoment(): iterable
    {
        foreach (['date', 'datetime', 'datetimetz', 'time', 'dateinterval'] as $type) {
            yield "{$type}: a text" => [$type, 's3cr3t', 'string'];
            yield "{$type}: a timestamp" => [$type, 1764238272, 'int'];
            yield "{$type}: false" => [$type, false, 'bool'];
        }

        yield 'dateinterval: a duration as text' => ['dateinterval', 'P1D', 'string'];
        yield 'dateinterval: a day' => ['dateinterval', new \DateTimeImmutable('2026-11-27'), 'DateTimeImmutable'];
        yield 'date: a duration' => ['date', new \DateInterval('P1D'), 'DateInterval'];
        yield 'date: a day as text' => ['date', '2026-11-27', 'string'];
    }

    /** The database would read a text or a number of the caller in its own way, so only an object of PHP is written. */
    #[DataProvider('valuesThatAreNoMoment')]
    #[Group('fail-closed')]
    #[Test]
    public function onlyAnObjectIsWrittenAsAMoment(string $type, mixed $value, string $phpType): void
    {
        try {
            (new TypeRegistry())->get($type)->convertToDatabaseValue($value, self::platform());
            self::fail('the value was written');
        } catch (UnwritableValueException $e) {
            self::assertSame([$phpType, $type], [$e->phpType, $e->dbType]);
            self::assertStringNotContainsString('s3cr3t', $e->getMessage());
        }
    }

    /** @return iterable<string, array{0: \DateTimeInterface, 1: string, 2: string, 3?: Platform}> */
    public static function momentsToWrite(): iterable
    {
        $moment = new \DateTimeImmutable('2026-11-27 10:11:12.987654+02:00');
        $mySql = new MySqlPlatform(new PlatformVersion('mysql', 8));

        foreach (['immutable' => $moment, 'mutable' => \DateTime::createFromImmutable($moment)] as $kind => $value) {
            yield "{$kind}: date" => [$value, 'date', '2026-11-27'];
            yield "{$kind}: time" => [$value, 'time', '10:11:12'];
            yield "{$kind}: datetime" => [$value, 'datetime', '2026-11-27 10:11:12'];
            yield "{$kind}: datetimetz" => [$value, 'datetimetz', '2026-11-27 10:11:12+02:00'];
            yield "{$kind}: datetimetz on MySQL, in UTC" => [$value, 'datetimetz', '2026-11-27 08:11:12', $mySql];
        }
    }

    /** The parts that a type does not store are dropped, and the object of the caller keeps its zone. */
    #[DataProvider('momentsToWrite')]
    #[Test]
    public function aMomentIsWrittenWithThePartsThatItsTypeStores(\DateTimeInterface $value, string $type, string $written, ?Platform $platform = null): void
    {
        self::assertSame($written, (new TypeRegistry())->get($type)->convertToDatabaseValue($value, $platform ?? self::platform()));
        self::assertSame('2026-11-27 10:11:12.987654 +02:00', $value->format(self::FORMAT));
    }

    /** A text column of SQLite may hold an empty text where nothing was entered. */
    #[TestWith(['date'])]
    #[TestWith(['datetime'])]
    #[TestWith(['datetimetz'])]
    #[TestWith(['time'])]
    #[TestWith(['dateinterval'])]
    #[TestWith(['json'])]
    #[Test]
    public function anEmptyTextHoldsNoValue(string $type): void
    {
        self::assertNull(self::read($type, ''));
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function numbers(): iterable
    {
        yield 'every digit' => ['bigint', '18446744073709551615'];
        yield 'a sum' => ['bigint', '42.0'];
        yield 'negative' => ['decimal', '-0.10'];
        yield 'filled with zeros' => ['decimal', '00042'];
        yield 'with an exponent' => ['decimal', '1.0E+25'];
        yield 'no number of PostgreSQL' => ['decimal', 'NaN'];
        yield 'no end' => ['decimal', 'Infinity'];
        yield 'no start' => ['decimal', '-Infinity'];
        yield 'what PHP writes for it' => ['decimal', '-INF'];
    }

    #[DataProvider('numbers')]
    #[Test]
    public function aNumberKeepsItsText(string $type, string $text): void
    {
        self::assertSame($text, self::read($type, $text));
        self::assertSame($text, (new TypeRegistry())->get($type)->convertToDatabaseValue($text, self::platform()));
    }

    /** @return iterable<array{mixed, bool}> */
    public static function booleans(): iterable
    {
        foreach ([true, 1, 2, 1.0, '1', '2', 't', 'true', 'TRUE', 'yes', 'on'] as $value) {
            yield [$value, true];
        }
        foreach ([false, 0, 0.0, '0', '0.0', 'f', 'false', 'no', 'off', ''] as $value) {
            yield [$value, false];
        }
    }

    #[DataProvider('booleans')]
    #[Test]
    public function aBooleanIsReadFromItsNumberOrItsWord(mixed $value, bool $expected): void
    {
        self::assertSame($expected, self::read('boolean', $value));
    }

    /** json_encode() gives a float the digits of this setting: an old php.ini has 17 or 100, and 19.9 was 19.899999999999999 with it. */
    #[TestWith(['-1'])]
    #[TestWith(['5'])]
    #[TestWith(['14'])]
    #[TestWith(['17'])]
    #[TestWith(['100'])]
    #[Test]
    public function aDocumentHasTheDigitsOfItsFloatsWhateverTheSetting(string $precision): void
    {
        $floats = ['amount' => 1234567890123.45, 'sum' => 0.1 + 0.2, 'rate' => 19.9, 'small' => -2.5e-7];

        [$written, $setting] = PhpSettings::during(['serialize_precision' => $precision], static fn(): array => [
            (new TypeRegistry())->get('json')->convertToDatabaseValue($floats, self::platform()),
            ini_get('serialize_precision'),
        ]);

        self::assertSame('{"amount":1234567890123.45,"sum":0.30000000000000004,"rate":19.9,"small":-2.5e-7}', $written);
        self::assertSame($floats, self::read('json', $written));
        self::assertSame($precision, $setting, 'the application keeps its setting');
    }

    #[Test]
    public function aRefusedDocumentLeavesTheSettingAsItWas(): void
    {
        $setting = PhpSettings::during(['serialize_precision' => '14'], static function (): string|false {
            try {
                (new TypeRegistry())->get('json')->convertToDatabaseValue(['end' => INF], self::platform());
                self::fail('the document was written');
            } catch (UnwritableValueException) {
            }

            return ini_get('serialize_precision');
        });

        self::assertSame('14', $setting);
    }

    /** Such a host keeps the digits of its setting, but it can write. */
    #[Test]
    public function aDocumentIsWrittenOnAHostWithoutIniSet(): void
    {
        $process = proc_open(
            command: [PHP_BINARY, '-d', 'serialize_precision=14', '-d', 'disable_functions=ini_set', dirname(__DIR__) . '/Fixture/write-json.php'],
            descriptor_spec: [1 => ['pipe', 'w']],
            pipes: $pipes,
        );
        self::assertIsResource($process);
        $written = stream_get_contents($pipes[1]);

        self::assertSame([0, '{"amount":1234567890123.4}'], [proc_close($process), $written]);
    }

    /** The type does not check it: PostgreSQL does, and elsewhere the column holds any text. */
    #[Test]
    public function aUuidPassesThrough(): void
    {
        self::assertSame('no uuid', self::read('uuid', 'no uuid'));
    }

    private static function read(string $type, mixed $value, ?Platform $platform = null): mixed
    {
        return (new TypeRegistry())->get($type)->convertToPhpValue($value, $platform ?? self::platform());
    }

    private static function platform(): Platform
    {
        return new PostgreSqlPlatform(new PlatformVersion('postgresql', 16));
    }

    /** 'false' was written as true. */
    #[DataProvider('booleans')]
    #[Test]
    public function aBooleanIsWrittenByTheWordsThatAreRead(mixed $value, bool $expected): void
    {
        self::assertSame((int) $expected, (new TypeRegistry())->get('boolean')->convertToDatabaseValue($value, self::platform()));
    }

    /** @return iterable<string, array{mixed}> */
    public static function valuesThatAreNoBoolean(): iterable
    {
        yield 'another word' => ['maybe'];
        yield 'a list' => [[true]];
        yield 'an object' => [new \stdClass()];
    }

    #[DataProvider('valuesThatAreNoBoolean')]
    #[Group('fail-closed')]
    #[Test]
    public function aValueThatIsNoBooleanIsNotWritten(mixed $value): void
    {
        $this->expectException(UnwritableValueException::class);

        (new TypeRegistry())->get('boolean')->convertToDatabaseValue($value, self::platform());
    }
}
