<?php

namespace App\Doctrine\Type;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\Exception\InvalidFormat;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\PhpDateTimeMappingType;
use Doctrine\DBAL\Types\Type;

/**
 * Project-wide date type: an exact instant, microsecond precision, always UTC.
 *
 * - PostgreSQL column: TIMESTAMP(6) WITH TIME ZONE (an absolute instant, independent
 *   of the session time zone; Doctrine's built-in date types truncate to seconds).
 * - PHP value: \DateTimeImmutable, always returned in the UTC time zone.
 * - Any \DateTimeImmutable is accepted on write and converted to UTC first.
 *
 * Registered in config/packages/doctrine.yaml as "utc_datetime_immutable_micro"
 * (also mapped to the "timestamptz" database type so that schema introspection
 * recognises it). Use it for every date/time column: see docs/architecture.md.
 */
final class UtcDateTimeImmutableMicroType extends Type implements PhpDateTimeMappingType
{
    public const string NAME = 'utc_datetime_immutable_micro';

    private const string DATABASE_FORMAT = 'Y-m-d H:i:s.uP';

    private static ?\DateTimeZone $utc = null;

    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        if ($platform instanceof PostgreSQLPlatform) {
            return 'TIMESTAMP(6) WITH TIME ZONE';
        }

        return $platform->getDateTimeTzTypeDeclarationSQL($column);
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if ($value instanceof \DateTimeImmutable) {
            return $value->setTimezone(self::utc())->format(self::DATABASE_FORMAT);
        }

        throw InvalidType::new($value, self::class, ['null', \DateTimeImmutable::class]);
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?\DateTimeImmutable
    {
        if (null === $value) {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value)->setTimezone(self::utc());
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::class, ['null', 'string', \DateTimeImmutable::class]);
        }

        try {
            // PostgreSQL returns e.g. "2026-11-02 10:15:30.123456+00" (fraction omitted when zero).
            return new \DateTimeImmutable($value, self::utc())->setTimezone(self::utc());
        } catch (\Exception $e) {
            throw InvalidFormat::new($value, self::class, self::DATABASE_FORMAT, $e);
        }
    }

    private static function utc(): \DateTimeZone
    {
        return self::$utc ??= new \DateTimeZone('UTC');
    }
}
