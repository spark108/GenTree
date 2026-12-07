<?php

declare(strict_types=1);

namespace GenTree;

use InvalidArgumentException;
use PDO;

final class PersonIdentityRepository
{
    private const TABLES = [
        'alternate_names' => 'person_alternate_names',
        'titles' => 'person_titles',
    ];

    public function __construct(private readonly PDO $pdo, private readonly int $treeId)
    {
    }

    public function attach(array $people, ?int $personId = null): array
    {
        if (!$people) {
            return [];
        }

        $peopleById = [];
        foreach ($people as $person) {
            $peopleById[$person['id']] = $person + ['alternate_names' => [], 'titles' => []];
        }

        $scope = $personId === null ? 'p.tree_id = ?' : 'p.tree_id = ? AND p.id = ?';
        $ids = $personId === null ? [$this->treeId] : [$this->treeId, $personId];
        foreach (self::TABLES as $collection => $table) {
            $statement = $this->pdo->prepare(
                "SELECT entry.* FROM {$table} entry JOIN persons p ON p.id = entry.person_id
                 WHERE {$scope} ORDER BY entry.person_id, entry.id"
            );
            $statement->execute($ids);
            foreach ($statement->fetchAll() as $entry) {
                $ownerId = $entry['person_id'];
                unset($entry['person_id']);
                if (isset($peopleById[$ownerId])) {
                    $peopleById[$ownerId][$collection][] = $entry;
                }
            }
        }

        return array_values($peopleById);
    }

    public function addForNewPerson(int $personId, array $input): void
    {
        foreach (array_keys(self::TABLES) as $collection) {
            if (!array_key_exists($collection, $input)) continue;
            $entries = $input[$collection];
            if (!is_array($entries) || !array_is_list($entries)) {
                throw new InvalidArgumentException('Укажите список имён или титулов.');
            }
            foreach ($entries as $entry) {
                if (!is_array($entry)) {
                    throw new InvalidArgumentException('Некорректная запись имени или титула.');
                }
                $this->create($personId, $collection, $entry);
            }
        }
    }

    public function replaceForPerson(int $personId, array $input): void
    {
        foreach (self::TABLES as $table) {
            $statement = $this->pdo->prepare(
                "DELETE FROM {$table} WHERE person_id = (SELECT id FROM persons WHERE id = ? AND tree_id = ?)"
            );
            $statement->execute([$personId, $this->treeId]);
        }
        $this->addForNewPerson($personId, $input);
    }

    public function create(int $personId, string $collection, array $input): array
    {
        $table = self::TABLES[$collection];
        $entry = $this->validate($collection, $input);
        $columns = array_keys($entry);
        $statement = $this->pdo->prepare(
            "INSERT INTO {$table} (person_id, " . implode(', ', $columns) . ')
             SELECT id, :' . implode(', :', $columns) . ' FROM persons
             WHERE id = :person_id AND tree_id = :tree_id'
        );
        $statement->execute($entry + ['person_id' => $personId, 'tree_id' => $this->treeId]);
        if ($statement->rowCount() !== 1) {
            throw new InvalidArgumentException('Человек не найден.');
        }

        return ['id' => (int) $this->pdo->lastInsertId()] + $entry;
    }

    public function update(int $personId, string $collection, int $entryId, array $input): array
    {
        $table = self::TABLES[$collection];
        $entry = $this->validate($collection, $input);
        $fields = array_map(static fn (string $key): string => "{$key} = :{$key}", array_keys($entry));
        $statement = $this->pdo->prepare(
            "UPDATE {$table} SET " . implode(', ', $fields) . '
             WHERE id = :id AND person_id = (
                 SELECT id FROM persons WHERE id = :person_id AND tree_id = :tree_id
             )'
        );
        $statement->execute($entry + ['id' => $entryId, 'person_id' => $personId, 'tree_id' => $this->treeId]);
        if ($statement->rowCount() !== 1) {
            throw new InvalidArgumentException('Запись не найдена.');
        }

        return ['id' => $entryId] + $entry;
    }

    public function delete(int $personId, string $collection, int $entryId): void
    {
        $table = self::TABLES[$collection];
        $statement = $this->pdo->prepare(
            "DELETE FROM {$table} WHERE id = :id AND person_id = (
                 SELECT id FROM persons WHERE id = :person_id AND tree_id = :tree_id
             )"
        );
        $statement->execute(['id' => $entryId, 'person_id' => $personId, 'tree_id' => $this->treeId]);
        if ($statement->rowCount() !== 1) {
            throw new InvalidArgumentException('Запись не найдена.');
        }
    }

    private function validate(string $collection, array $input): array
    {
        $name = $this->text($input['name'] ?? '', $collection === 'titles' ? 'Название титула' : 'Вариант имени');
        if ($name === '') {
            throw new InvalidArgumentException($collection === 'titles' ? 'Укажите название титула.' : 'Укажите вариант имени.');
        }
        if ($collection === 'alternate_names') {
            $kind = $input['kind'] ?? 'other';
            if (!in_array($kind, ['other', 'original', 'nickname', 'pseudonym', 'former'], true)) {
                throw new InvalidArgumentException('Выберите допустимый тип имени.');
            }
            return ['name' => $name, 'kind' => $kind];
        }

        $granted = PartialDate::normalize($this->text($input['granted_on'] ?? '', 'Дата присвоения'), 'присвоения титула');
        $revoked = PartialDate::normalize($this->text($input['revoked_on'] ?? '', 'Дата снятия'), 'снятия титула');
        if (PartialDate::isAfter($granted, $revoked)) {
            throw new InvalidArgumentException('Дата снятия титула должна быть не раньше даты присвоения.');
        }

        return [
            'name' => $name,
            'granted_on' => $granted,
            'revoked_on' => $revoked,
            'grant_place' => $this->text($input['grant_place'] ?? '', 'Место присвоения'),
            'granted_by' => $this->text($input['granted_by'] ?? '', 'Кем присвоен'),
        ];
    }

    private function text(mixed $value, string $label): string
    {
        if (!is_string($value) || !preg_match('/^[^\p{Cc}]{0,160}$/uD', trim($value))) {
            throw new InvalidArgumentException("Поле «{$label}» должно содержать текст до 160 символов.");
        }
        return trim($value);
    }
}
