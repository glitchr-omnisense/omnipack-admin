<?php

namespace Base\Admin\Context;

use Base\Database\Mapping\EntityShape;
use Base\Field\FieldDescriptor;
use Base\Field\Kind;

/**
 * The time zone in which the back office shows and reads the moments its records keep (when an order was placed,
 * when an article is published), the same in a list, a record, a form and a date filter.
 *
 * It is the visitor's, PHP's default zone, which omnibase sets for the request from the visitor's cookie. A visitor
 * whose zone is not known (that cookie refused, or not there yet) leaves PHP in UTC: the application's own zone then,
 * the date.timezone of its PHP configuration.
 *
 * Only the columns that keep a moment, written in UTC and read back as UTC: datetime_immutable is a wall clock (a
 * table booked at 20:00, wherever it is read from), a date is a calendar day. What is stored never moves.
 *
 * @internal
 */
final class MomentZone
{
    /** The columns that keep a moment (omnibase's docs, "Time and time zones"). */
    private const MOMENTS = ['datetime', 'datetimetz', 'utc_datetime', 'utc_datetime_immutable'];

    private function __construct()
    {
    }

    public static function current(): \DateTimeZone
    {
        $zone = date_default_timezone_get();
        if ('UTC' === $zone && \in_array($application = (string) \ini_get('date.timezone'), timezone_identifiers_list(), true)) {
            $zone = $application;
        }

        return new \DateTimeZone($zone);
    }

    /** Whether that property keeps a moment. */
    public static function isMoment(?EntityShape $shape, ?string $property): bool
    {
        return null !== $shape && null !== $property && $shape->hasField($property)
            && \in_array($shape->fieldType($property), self::MOMENTS, true);
    }

    /** Whether that field shows a moment with its time: not one that picks a day (a birthdate, kept at midnight). */
    public static function shows(FieldDescriptor $field, ?EntityShape $shape): bool
    {
        if (!\in_array($field->getKind(), [Kind::DATETIME, Kind::DATETIME_PICKER], true) || !self::isMoment($shape, $field->getProperty())) {
            return false;
        }

        $options = $field->getFormTypeOptions();
        $picker = $options['datetimepicker'] ?? [];
        $format = $options['format'] ?? null;

        return false !== (\is_array($picker) ? $picker['enableTime'] ?? null : null)
            && (!\is_string($format) || 1 === preg_match('/[HhKk]/', $format));
    }
}
