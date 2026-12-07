<?php

declare(strict_types=1);

namespace GenTree;

use InvalidArgumentException;
use PDO;

final class FamilyRepository
{
    private const PERSON_TEXT_FIELDS = [
        'first_name', 'patronymic', 'last_name', 'maiden_name', 'gender', 'birth_date',
        'death_date', 'is_deceased', 'birth_place', 'death_place', 'burial_place', 'occupation', 'bio',
    ];
    private const PERSON_FIELDS = [...self::PERSON_TEXT_FIELDS, 'accent'];
    private readonly PersonIdentityRepository $identity;

    public function __construct(private readonly PDO $pdo, private readonly int $treeId = TreeRepository::MAIN_ID)
    {
        $this->identity = new PersonIdentityRepository($pdo, $treeId);
    }

    public function tree(): array
    {
        $people = $this->pdo->prepare(
            'SELECT id, first_name, patronymic, last_name, maiden_name, gender, birth_date, death_date,
                    is_deceased, birth_place, death_place, burial_place, occupation, bio, accent, photo_path, photo_original_path
             FROM persons WHERE tree_id = ? ORDER BY birth_date, id'
        );
        $people->execute([$this->treeId]);

        $relationships = $this->pdo->prepare(
            'SELECT r.id, r.type, r.person1_id, r.person2_id
             FROM relationships r JOIN persons p ON p.id = r.person1_id
             WHERE p.tree_id = ? ORDER BY r.id'
        );
        $relationships->execute([$this->treeId]);

        return [
            'people' => $this->identity->attach($people->fetchAll()),
            'relationships' => $relationships->fetchAll(),
            'settings' => $this->settings(),
        ];
    }

    public function settings(): array
    {
        $statement = $this->pdo->prepare(
            'SELECT main_branch_person_id, family_head_person_id,
                    default_tree_view_mode, default_show_ghost_cards, default_tree_line_style,
                    default_free_layout_enabled
             FROM trees WHERE id = ?'
        );
        $statement->execute([$this->treeId]);
        $settings = $statement->fetch();
        $settings['main_branch_person_id'] = $settings['main_branch_person_id'] !== null
            ? (int) $settings['main_branch_person_id'] : null;
        $settings['family_head_person_id'] = $settings['family_head_person_id'] !== null
            ? (int) $settings['family_head_person_id'] : null;
        $settings['default_show_ghost_cards'] = (int) $settings['default_show_ghost_cards'];
        $settings['default_free_layout_enabled'] = (int) $settings['default_free_layout_enabled'];
        if ($settings['default_free_layout_enabled'] === 1) $settings['default_tree_view_mode'] = 'free';

        return $settings;
    }

    public function updateTreeSettings(array $input): array
    {
        $updates = [];
        $values = [];
        foreach (['main_branch_person_id', 'family_head_person_id'] as $field) {
            if (!array_key_exists($field, $input)) continue;
            $personId = (int) ($input[$field] ?? 0);
            if ($personId > 0) $this->findPerson($personId);
            $updates[] = $field . ' = ?';
            $values[] = $personId > 0 ? $personId : null;
        }
        if (array_key_exists('default_tree_view_mode', $input)) {
            $mode = (string) $input['default_tree_view_mode'];
            if (!in_array($mode, ['compact', 'unions', 'free'], true)) {
                throw new InvalidArgumentException('Некорректный режим дерева.');
            }
            $updates[] = 'default_tree_view_mode = ?';
            $values[] = $mode === 'free' ? 'compact' : $mode;
            $updates[] = 'default_free_layout_enabled = ?';
            $values[] = $mode === 'free' ? 1 : 0;
        }
        if (array_key_exists('default_show_ghost_cards', $input)) {
            $updates[] = 'default_show_ghost_cards = ?';
            $values[] = filter_var($input['default_show_ghost_cards'], FILTER_VALIDATE_BOOL) ? 1 : 0;
        }
        if (array_key_exists('default_tree_line_style', $input)) {
            $style = (string) $input['default_tree_line_style'];
            if (!in_array($style, ['orthogonal', 'straight'], true)) {
                throw new InvalidArgumentException('Некорректный тип линий.');
            }
            $updates[] = 'default_tree_line_style = ?';
            $values[] = $style;
        }
        if (!$updates) {
            throw new InvalidArgumentException('Не указана настройка дерева.');
        }
        $values[] = $this->treeId;
        $statement = $this->pdo->prepare(
            'UPDATE trees SET ' . implode(', ', $updates) . ' WHERE id = ?'
        );
        $statement->execute($values);
        return $this->settings();
    }

    public function treePositions(): array
    {
        $statement = $this->pdo->prepare(
            'SELECT c.person_id, c.x, c.y FROM tree_card_positions c JOIN persons p ON p.id = c.person_id WHERE p.tree_id = ?'
        );
        $statement->execute([$this->treeId]);
        return array_map(static fn (array $row): array => [
            'person_id' => (int) $row['person_id'], 'x' => (float) $row['x'], 'y' => (float) $row['y'],
        ], $statement->fetchAll());
    }

    public function setTreePosition(int $personId, array $input): array
    {
        $this->findPerson($personId);
        $x = max(0.0, min(100000.0, (float) ($input['x'] ?? 0)));
        $y = max(0.0, min(100000.0, (float) ($input['y'] ?? 0)));
        $statement = $this->pdo->prepare(
            'INSERT INTO tree_card_positions (person_id, x, y) VALUES (?, ?, ?)
             ON CONFLICT(person_id) DO UPDATE SET x = excluded.x, y = excluded.y, updated_at = CURRENT_TIMESTAMP'
        );
        $statement->execute([$personId, $x, $y]);
        return ['person_id' => $personId, 'x' => $x, 'y' => $y];
    }

    public function setTreePositions(mixed $positions): array
    {
        if (!is_array($positions) || count($positions) > 5000) {
            throw new InvalidArgumentException('Некорректный список позиций.');
        }
        $people = $this->pdo->prepare('SELECT id FROM persons WHERE tree_id = ?');
        $people->execute([$this->treeId]);
        $personIds = array_fill_keys($people->fetchAll(PDO::FETCH_COLUMN), true);
        $normalized = [];
        foreach ($positions as $position) {
            if (!is_array($position)) throw new InvalidArgumentException('Некорректная позиция карточки.');
            $personId = (int) ($position['person_id'] ?? 0);
            if ($personId <= 0 || !isset($personIds[$personId])) {
                throw new InvalidArgumentException('Один из выбранных людей не найден.');
            }
            if (!is_numeric($position['x'] ?? null) || !is_numeric($position['y'] ?? null)) {
                throw new InvalidArgumentException('Некорректные координаты карточки.');
            }
            $normalized[$personId] = [
                'person_id' => $personId,
                'x' => max(0.0, min(100000.0, (float) $position['x'])),
                'y' => max(0.0, min(100000.0, (float) $position['y'])),
            ];
        }

        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare(
                'INSERT INTO tree_card_positions (person_id, x, y) VALUES (?, ?, ?)
                 ON CONFLICT(person_id) DO UPDATE SET x = excluded.x, y = excluded.y, updated_at = CURRENT_TIMESTAMP'
            );
            foreach ($normalized as $position) {
                $statement->execute([$position['person_id'], $position['x'], $position['y']]);
            }
            if ($ownsTransaction) $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
        return array_values($normalized);
    }

    public function createPerson(array $input): array
    {
        $data = $this->validatePerson($input);
        $this->pdo->beginTransaction();
        try {
            $id = $this->insertPerson($data);
            $this->identity->addEntries($id, $input);

            foreach ($input['parent_ids'] ?? [] as $parentId) {
                $this->createRelationshipInternal('parent', (int) $parentId, $id);
            }
            foreach ($this->spouseIdsFromInput($input) as $spouseId) {
                $this->createRelationshipInternal('spouse', $spouseId, $id);
            }
            foreach ($input['child_ids'] ?? [] as $childId) {
                $this->createRelationshipInternal('parent', $id, (int) $childId);
            }

            $person = $this->findPersonWithIdentity($id);
            $this->pdo->commit();
            return $person;
        } catch (\Throwable $exception) {
            $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function updatePerson(int $id, array $input): array
    {
        $merged = array_replace(
            array_intersect_key($this->findPerson($id), array_flip(self::PERSON_FIELDS)),
            array_intersect_key($input, array_flip(self::PERSON_FIELDS))
        );
        $data = $this->validatePerson($merged);

        $this->pdo->beginTransaction();
        try {
            $this->writePerson($id, $data);
            $this->identity->addEntries($id, $input);

            if (array_key_exists('parent_ids', $input)) {
                $deleteParents = $this->pdo->prepare(
                    "DELETE FROM relationships WHERE type = 'parent' AND person2_id = ?"
                );
                $deleteParents->execute([$id]);
                foreach (array_unique(array_map('intval', (array) $input['parent_ids'])) as $parentId) {
                    if ($parentId > 0) {
                        $this->createRelationshipInternal('parent', $parentId, $id);
                    }
                }
            }

            if (array_key_exists('spouse_ids', $input) || array_key_exists('spouse_id', $input)) {
                $deleteSpouse = $this->pdo->prepare(
                    "DELETE FROM relationships
                     WHERE type = 'spouse' AND (person1_id = ? OR person2_id = ?)"
                );
                $deleteSpouse->execute([$id, $id]);
                foreach ($this->spouseIdsFromInput($input) as $spouseId) {
                    $this->createRelationshipInternal('spouse', $id, $spouseId);
                }
            }

            if (array_key_exists('child_ids', $input)) {
                $deleteChildren = $this->pdo->prepare(
                    "DELETE FROM relationships WHERE type = 'parent' AND person1_id = ?"
                );
                $deleteChildren->execute([$id]);
                foreach (array_unique(array_map('intval', (array) $input['child_ids'])) as $childId) {
                    if ($childId > 0) {
                        $this->createRelationshipInternal('parent', $id, $childId);
                    }
                }
            }

            $person = $this->findPersonWithIdentity($id);
            $this->pdo->commit();
            return $person;
        } catch (\Throwable $exception) {
            $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function personSnapshot(int $id): array
    {
        $person = $this->findPersonWithIdentity($id);
        $person['is_deceased'] = (bool) $person['is_deceased'];
        return array_intersect_key($person, array_flip(self::PERSON_TEXT_FIELDS)) + [
            'alternate_names' => array_map(
                static fn (array $entry): array => array_diff_key($entry, ['id' => true]),
                $person['alternate_names']
            ),
            'titles' => array_map(
                static fn (array $entry): array => array_diff_key($entry, ['id' => true]),
                $person['titles']
            ),
        ];
    }

    public function restorePerson(?int $id, array $snapshot): int
    {
        $input = array_intersect_key($snapshot, array_flip(self::PERSON_TEXT_FIELDS));
        foreach ($input as $field => $value) {
            $valid = $value === null || ($field === 'is_deceased'
                ? in_array($value, [0, 1, false, true], true)
                : is_string($value));
            if (!$valid) {
                throw new InvalidArgumentException("Некорректное значение поля «{$field}» в JSON.");
            }
        }
        $identity = ['alternate_names' => $snapshot['alternate_names'] ?? [], 'titles' => $snapshot['titles'] ?? []];

        $this->pdo->beginTransaction();
        try {
            if ($id === null) {
                $id = $this->insertPerson($this->validatePerson($input));
                $this->identity->addEntries($id, $identity);
            } else {
                $previous = $this->findPerson($id);
                $this->writePerson($id, $this->validatePerson($input + ['accent' => $previous['accent']]));
                $this->identity->replaceForPerson($id, $identity);
            }
            $this->pdo->commit();
            return $id;
        } catch (\Throwable $exception) {
            $this->pdo->rollBack();
            throw $exception;
        }
    }

    private function insertPerson(array $data): int
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO persons
             (tree_id, first_name, patronymic, last_name, maiden_name, gender, birth_date, death_date,
              is_deceased, birth_place, death_place, burial_place, occupation, bio, accent)
             VALUES (:tree_id, :first_name, :patronymic, :last_name, :maiden_name, :gender, :birth_date, :death_date,
                     :is_deceased, :birth_place, :death_place, :burial_place, :occupation, :bio, :accent)'
        );
        $statement->execute($data + ['tree_id' => $this->treeId]);
        return (int) $this->pdo->lastInsertId();
    }

    private function writePerson(int $id, array $data): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE persons SET
             first_name = :first_name, patronymic = :patronymic, last_name = :last_name,
             maiden_name = :maiden_name, gender = :gender, birth_date = :birth_date,
             death_date = :death_date, is_deceased = :is_deceased,
             birth_place = :birth_place, death_place = :death_place, burial_place = :burial_place,
             occupation = :occupation, bio = :bio, accent = :accent, updated_at = CURRENT_TIMESTAMP
             WHERE id = :id AND tree_id = :tree_id'
        );
        $statement->execute($data + ['id' => $id, 'tree_id' => $this->treeId]);
    }

    public function deletePerson(int $id): void
    {
        $statement = $this->pdo->prepare('DELETE FROM persons WHERE id = ? AND tree_id = ?');
        $statement->execute([$id, $this->treeId]);
        if ($statement->rowCount() === 0) {
            throw new InvalidArgumentException('Человек не найден.');
        }
    }

    public function createRelationship(array $input): array
    {
        $type = (string) ($input['type'] ?? '');
        $first = (int) ($input['person1_id'] ?? 0);
        $second = (int) ($input['person2_id'] ?? 0);
        return $this->createRelationshipInternal($type, $first, $second);
    }

    public function deleteRelationship(int $id): void
    {
        $statement = $this->pdo->prepare(
            'DELETE FROM relationships WHERE id = ? AND person1_id IN (SELECT id FROM persons WHERE tree_id = ?)'
        );
        $statement->execute([$id, $this->treeId]);
        if ($statement->rowCount() === 0) {
            throw new InvalidArgumentException('Связь не найдена.');
        }
    }

    public function setPhoto(int $id, string $originalPath, string $croppedPath): array
    {
        $this->findPerson($id);
        $statement = $this->pdo->prepare(
            'UPDATE persons
             SET photo_original_path = ?, photo_path = ?, updated_at = CURRENT_TIMESTAMP
             WHERE id = ? AND tree_id = ?'
        );
        $statement->execute([$originalPath, $croppedPath, $id, $this->treeId]);
        return $this->findPersonWithIdentity($id);
    }

    private function createRelationshipInternal(string $type, int $first, int $second): array
    {
        if (!in_array($type, ['parent', 'spouse'], true)) {
            throw new InvalidArgumentException('Неизвестный тип связи.');
        }
        if ($first <= 0 || $second <= 0 || $first === $second) {
            throw new InvalidArgumentException('Выберите двух разных людей.');
        }

        $this->findPerson($first);
        $this->findPerson($second);

        if ($type === 'spouse' && $first > $second) {
            [$first, $second] = [$second, $first];
        }

        $statement = $this->pdo->prepare(
            'INSERT OR IGNORE INTO relationships (type, person1_id, person2_id) VALUES (?, ?, ?)'
        );
        $statement->execute([$type, $first, $second]);

        $find = $this->pdo->prepare(
            'SELECT id, type, person1_id, person2_id
             FROM relationships WHERE type = ? AND person1_id = ? AND person2_id = ?'
        );
        $find->execute([$type, $first, $second]);
        return $find->fetch();
    }

    private function spouseIdsFromInput(array $input): array
    {
        $values = array_key_exists('spouse_ids', $input)
            ? (array) $input['spouse_ids']
            : (isset($input['spouse_id']) ? [$input['spouse_id']] : []);

        return array_values(array_unique(array_filter(
            array_map('intval', $values),
            static fn (int $id): bool => $id > 0
        )));
    }

    public function findPerson(int $id): array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, first_name, patronymic, last_name, maiden_name, gender, birth_date, death_date,
                    is_deceased, birth_place, death_place, burial_place, occupation, bio, accent, photo_path, photo_original_path
             FROM persons WHERE id = ? AND tree_id = ?'
        );
        $statement->execute([$id, $this->treeId]);
        $person = $statement->fetch();
        if (!$person) {
            throw new InvalidArgumentException('Человек не найден.');
        }
        return $person;
    }

    private function findPersonWithIdentity(int $id): array
    {
        return $this->identity->attach([$this->findPerson($id)], $id)[0];
    }

    private function validatePerson(array $input): array
    {
        $firstName = trim((string) ($input['first_name'] ?? ''));
        $lastName = trim((string) ($input['last_name'] ?? ''));
        $gender = (string) ($input['gender'] ?? 'other');

        if ($firstName === '' || $lastName === '') {
            throw new InvalidArgumentException('Имя и фамилия обязательны.');
        }
        if (!in_array($gender, ['male', 'female', 'other'], true)) {
            throw new InvalidArgumentException('Некорректно указан пол.');
        }

        $result = [];
        foreach (self::PERSON_FIELDS as $field) {
            if ($field === 'is_deceased') {
                continue;
            }
            $value = $input[$field] ?? '';
            $result[$field] = is_string($value) ? trim($value) : '';
        }
        $result['first_name'] = $firstName;
        $result['last_name'] = $lastName;
        $result['gender'] = $gender;
        $result['birth_date'] = PartialDate::normalize($result['birth_date'], 'рождения');
        $result['death_date'] = PartialDate::normalize($result['death_date'], 'смерти');
        $result['is_deceased'] = in_array(
            $input['is_deceased'] ?? false,
            [true, 1, '1', 'true', 'on'],
            true
        ) || $result['death_date'] !== null ? 1 : 0;
        if ($result['is_deceased'] === 0) {
            $result['death_date'] = null;
            $result['death_place'] = '';
            $result['burial_place'] = '';
        }
        $result['accent'] = in_array($result['accent'], ['sage', 'rose', 'amber', 'blue', 'lavender'], true)
            ? $result['accent']
            : 'sage';

        return $result;
    }
}
