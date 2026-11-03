<?php

namespace App\Doctrine\Type;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\FloatType;

/**
 * Project-wide replacement of Doctrine's built-in "float" type (DOUBLE PRECISION): a PHP float
 * is stored exactly, whatever the php.ini settings.
 *
 * Why: the built-in type hands the PHP float as is to the driver, bound as a string parameter;
 * PDO then converts it with PHP's float-to-string conversion, which honours the `precision` ini
 * setting (14 significant digits by default), so e.g. 1/3 was stored as 0.33333333333333.
 * Here the value is converted to the shortest decimal string that reads back as the same
 * double (15, 16 or at most 17 significant digits, the `serialize_precision = -1` semantics),
 * independently of any ini setting. Non-finite values use PostgreSQL's spellings.
 *
 * Registered in config/packages/doctrine.yaml under the name "float" (Type::overrideType()):
 * every float column (task and sprint occurrence story points...) benefits without any
 * mapping change, and the SQL declaration is unchanged (no migration, schema still valid).
 */
final class RoundTripFloatType extends FloatType
{
    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if (\is_int($value)) {
            $value = (float) $value;
        }

        if (!\is_float($value)) {
            // Numeric strings (e.g. read back from the database) are passed through unchanged.
            if (\is_string($value) && is_numeric($value)) {
                return $value;
            }

            throw InvalidType::new($value, self::class, ['null', 'int', 'float', 'numeric-string']);
        }

        return self::toRoundTripString($value);
    }

    public static function toRoundTripString(float $value): string
    {
        if (is_nan($value)) {
            return 'NaN';
        }
        if (is_infinite($value)) {
            return $value > 0 ? 'Infinity' : '-Infinity';
        }

        // 17 significant digits always round-trip an IEEE 754 double; try shorter forms first.
        for ($digits = 15; $digits < 17; ++$digits) {
            $string = \sprintf('%.'.$digits.'G', $value);
            if ((float) $string === $value) {
                return $string;
            }
        }

        return \sprintf('%.17G', $value);
    }
}
