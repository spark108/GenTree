<?php

declare(strict_types=1);

namespace GenTree;

use InvalidArgumentException;

final class PartialDate
{
    public static function normalize(string $value, string $label): ?string
    {
        if ($value === '') {
            return null;
        }
        if (!preg_match('/^(\d{4})(?:-(\d{2})(?:-(\d{2}))?)?$/', $value, $matches)) {
            throw new InvalidArgumentException("Некорректно указана дата {$label}.");
        }

        $year = (int) $matches[1];
        $month = isset($matches[2]) ? (int) $matches[2] : null;
        $day = isset($matches[3]) ? (int) $matches[3] : null;
        if ($year < 1 || $year > 9999 || ($month !== null && ($month < 1 || $month > 12))) {
            throw new InvalidArgumentException("Некорректно указана дата {$label}.");
        }
        if ($day !== null && !checkdate((int) $month, $day, $year)) {
            throw new InvalidArgumentException("Такой даты {$label} не существует.");
        }

        return $value;
    }

    public static function isAfter(?string $first, ?string $second): bool
    {
        if ($first === null || $second === null) {
            return false;
        }

        return strncmp($first, $second, min(strlen($first), strlen($second))) > 0;
    }
}
