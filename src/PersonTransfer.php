<?php

declare(strict_types=1);

namespace GenTree;

use InvalidArgumentException;
use JsonException;

final class PersonTransfer
{
    public const MAX_JSON_BYTES = 8 * 1024 * 1024;

    public function __construct(private readonly FamilyRepository $repository)
    {
    }

    public function export(int $id): array
    {
        return $this->repository->personSnapshot($id);
    }

    public function import(?int $personId, string $json): int
    {
        $json = trim($json);
        // A copied AI reply may wrap its JSON in a single Markdown code block.
        if (preg_match('/\A```(?:json)?[ \t]*\R(.*)\R```\z/is', $json, $matches)) {
            $json = $matches[1];
        }
        try {
            $person = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('Не удалось прочитать JSON. Вставьте один объект с данными человека.');
        }
        if (!is_array($person) || array_is_list($person)) {
            throw new InvalidArgumentException('Вставьте один JSON-объект с данными человека.');
        }

        return $this->repository->restorePerson($personId, $person);
    }
}
