<?php

declare(strict_types=1);

namespace GenTree;

use PDO;

final class Database
{
    private PDO $pdo;
    private string $path;

    public function __construct(string $path)
    {
        $this->path = $path;
        $directory = dirname($path);
        if (!is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        $this->pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->pdo->exec('PRAGMA journal_mode = WAL');

        $this->migrate();
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    private function migrate(): void
    {
        $this->pdo->exec(
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS persons (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                first_name TEXT NOT NULL,
                patronymic TEXT NOT NULL DEFAULT '',
                last_name TEXT NOT NULL,
                maiden_name TEXT NOT NULL DEFAULT '',
                gender TEXT NOT NULL CHECK (gender IN ('male', 'female', 'other')),
                birth_date TEXT,
                death_date TEXT,
                is_deceased INTEGER NOT NULL DEFAULT 0 CHECK (is_deceased IN (0, 1)),
                birth_place TEXT NOT NULL DEFAULT '',
                death_place TEXT NOT NULL DEFAULT '',
                burial_place TEXT NOT NULL DEFAULT '',
                occupation TEXT NOT NULL DEFAULT '',
                bio TEXT NOT NULL DEFAULT '',
                accent TEXT NOT NULL DEFAULT 'sage',
                photo_path TEXT NOT NULL DEFAULT '',
                photo_original_path TEXT NOT NULL DEFAULT '',
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE IF NOT EXISTS relationships (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                type TEXT NOT NULL CHECK (type IN ('parent', 'spouse')),
                person1_id INTEGER NOT NULL,
                person2_id INTEGER NOT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (person1_id) REFERENCES persons(id) ON DELETE CASCADE,
                FOREIGN KEY (person2_id) REFERENCES persons(id) ON DELETE CASCADE,
                CHECK (person1_id <> person2_id),
                UNIQUE (type, person1_id, person2_id)
            );

            CREATE INDEX IF NOT EXISTS idx_relationships_first ON relationships(person1_id);
            CREATE INDEX IF NOT EXISTS idx_relationships_second ON relationships(person2_id);

            CREATE TABLE IF NOT EXISTS accounts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                username TEXT NOT NULL COLLATE NOCASE UNIQUE,
                password_hash TEXT NOT NULL,
                role TEXT NOT NULL CHECK (role IN ('admin', 'editor', 'reader')),
                person_id INTEGER UNIQUE,
                tree_view_mode TEXT NULL CHECK (tree_view_mode IN ('compact', 'unions')),
                show_ghost_cards INTEGER NULL CHECK (show_ghost_cards IN (0, 1)),
                tree_line_style TEXT NULL CHECK (tree_line_style IN ('orthogonal', 'straight')),
                free_layout_enabled INTEGER NULL CHECK (free_layout_enabled IN (0, 1)),
                alathea_subject TEXT NULL,
                alathea_email TEXT NOT NULL DEFAULT '',
                alathea_name TEXT NOT NULL DEFAULT '',
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (person_id) REFERENCES persons(id) ON DELETE SET NULL
            );

            CREATE INDEX IF NOT EXISTS idx_accounts_person ON accounts(person_id);
            CREATE TABLE IF NOT EXISTS archive_settings (
                id INTEGER PRIMARY KEY CHECK (id = 1),
                main_branch_person_id INTEGER NULL,
                family_head_person_id INTEGER NULL,
                default_tree_view_mode TEXT NOT NULL DEFAULT 'compact' CHECK (default_tree_view_mode IN ('compact', 'unions')),
                default_show_ghost_cards INTEGER NOT NULL DEFAULT 1 CHECK (default_show_ghost_cards IN (0, 1)),
                default_tree_line_style TEXT NOT NULL DEFAULT 'orthogonal' CHECK (default_tree_line_style IN ('orthogonal', 'straight')),
                default_free_layout_enabled INTEGER NOT NULL DEFAULT 0 CHECK (default_free_layout_enabled IN (0, 1)),
                alathea_client_id TEXT NOT NULL DEFAULT '',
                alathea_client_secret TEXT NOT NULL DEFAULT '',
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (main_branch_person_id) REFERENCES persons(id) ON DELETE SET NULL,
                FOREIGN KEY (family_head_person_id) REFERENCES persons(id) ON DELETE SET NULL
            );

            INSERT OR IGNORE INTO archive_settings (id) VALUES (1);

            CREATE TABLE IF NOT EXISTS tree_card_positions (
                person_id INTEGER PRIMARY KEY,
                x REAL NOT NULL,
                y REAL NOT NULL,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (person_id) REFERENCES persons(id) ON DELETE CASCADE
            );
            SQL
        );

        $accountColumns = array_column($this->pdo->query('PRAGMA table_info(accounts)')->fetchAll(), 'name');
        if (!in_array('tree_view_mode', $accountColumns, true)) {
            $this->pdo->exec("ALTER TABLE accounts ADD COLUMN tree_view_mode TEXT NULL CHECK (tree_view_mode IN ('compact', 'unions'))");
        }
        if (!in_array('show_ghost_cards', $accountColumns, true)) {
            $this->pdo->exec('ALTER TABLE accounts ADD COLUMN show_ghost_cards INTEGER NULL CHECK (show_ghost_cards IN (0, 1))');
        }
        if (!in_array('tree_line_style', $accountColumns, true)) {
            $this->pdo->exec("ALTER TABLE accounts ADD COLUMN tree_line_style TEXT NULL CHECK (tree_line_style IN ('orthogonal', 'straight'))");
        }
        if (!in_array('free_layout_enabled', $accountColumns, true)) {
            $this->pdo->exec('ALTER TABLE accounts ADD COLUMN free_layout_enabled INTEGER NULL CHECK (free_layout_enabled IN (0, 1))');
        }
        if (!in_array('alathea_subject', $accountColumns, true)) {
            $this->pdo->exec('ALTER TABLE accounts ADD COLUMN alathea_subject TEXT NULL');
        }
        if (!in_array('alathea_email', $accountColumns, true)) {
            $this->pdo->exec("ALTER TABLE accounts ADD COLUMN alathea_email TEXT NOT NULL DEFAULT ''");
        }
        if (!in_array('alathea_name', $accountColumns, true)) {
            $this->pdo->exec("ALTER TABLE accounts ADD COLUMN alathea_name TEXT NOT NULL DEFAULT ''");
        }
        $this->pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_accounts_alathea_subject ON accounts(alathea_subject) WHERE alathea_subject IS NOT NULL');
        $this->pdo->exec('PRAGMA optimize');
        $settingsColumns = array_column($this->pdo->query('PRAGMA table_info(archive_settings)')->fetchAll(), 'name');
        if (!in_array('default_tree_view_mode', $settingsColumns, true)) {
            $this->pdo->exec("ALTER TABLE archive_settings ADD COLUMN default_tree_view_mode TEXT NOT NULL DEFAULT 'compact' CHECK (default_tree_view_mode IN ('compact', 'unions'))");
        }
        if (!in_array('default_show_ghost_cards', $settingsColumns, true)) {
            $this->pdo->exec('ALTER TABLE archive_settings ADD COLUMN default_show_ghost_cards INTEGER NOT NULL DEFAULT 1 CHECK (default_show_ghost_cards IN (0, 1))');
            $this->pdo->exec('UPDATE archive_settings SET default_show_ghost_cards = 1 WHERE id = 1');
        }
        if (!in_array('default_tree_line_style', $settingsColumns, true)) {
            $this->pdo->exec("ALTER TABLE archive_settings ADD COLUMN default_tree_line_style TEXT NOT NULL DEFAULT 'orthogonal' CHECK (default_tree_line_style IN ('orthogonal', 'straight'))");
        }
        if (!in_array('default_free_layout_enabled', $settingsColumns, true)) {
            $this->pdo->exec('ALTER TABLE archive_settings ADD COLUMN default_free_layout_enabled INTEGER NOT NULL DEFAULT 0 CHECK (default_free_layout_enabled IN (0, 1))');
        }
        if (!in_array('alathea_client_id', $settingsColumns, true)) {
            $this->pdo->exec("ALTER TABLE archive_settings ADD COLUMN alathea_client_id TEXT NOT NULL DEFAULT ''");
        }
        if (!in_array('alathea_client_secret', $settingsColumns, true)) {
            $this->pdo->exec("ALTER TABLE archive_settings ADD COLUMN alathea_client_secret TEXT NOT NULL DEFAULT ''");
        }
        $positionColumns = array_column($this->pdo->query('PRAGMA table_info(tree_card_positions)')->fetchAll(), 'name');
        if (in_array('account_id', $positionColumns, true)) {
            $this->pdo->exec(
                'CREATE TABLE tree_card_positions_shared (
                    person_id INTEGER PRIMARY KEY,
                    x REAL NOT NULL,
                    y REAL NOT NULL,
                    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (person_id) REFERENCES persons(id) ON DELETE CASCADE
                );
                INSERT OR REPLACE INTO tree_card_positions_shared (person_id, x, y, updated_at)
                SELECT person_id, x, y, MAX(updated_at) FROM tree_card_positions GROUP BY person_id;
                DROP TABLE tree_card_positions;
                ALTER TABLE tree_card_positions_shared RENAME TO tree_card_positions;'
            );
        }

        $columns = $this->pdo->query('PRAGMA table_info(persons)')->fetchAll();
        $columnNames = array_column($columns, 'name');
        if (!in_array('photo_path', $columnNames, true)) {
            $this->pdo->exec("ALTER TABLE persons ADD COLUMN photo_path TEXT NOT NULL DEFAULT ''");
        }
        if (!in_array('photo_original_path', $columnNames, true)) {
            $this->pdo->exec("ALTER TABLE persons ADD COLUMN photo_original_path TEXT NOT NULL DEFAULT ''");
            $this->pdo->exec("UPDATE persons SET photo_original_path = photo_path WHERE photo_path <> ''");
        }
        if (!in_array('patronymic', $columnNames, true)) {
            $this->pdo->exec("ALTER TABLE persons ADD COLUMN patronymic TEXT NOT NULL DEFAULT ''");
        }
        if (!in_array('is_deceased', $columnNames, true)) {
            $this->pdo->exec("ALTER TABLE persons ADD COLUMN is_deceased INTEGER NOT NULL DEFAULT 0");
            $this->pdo->exec("UPDATE persons SET is_deceased = 1 WHERE death_date IS NOT NULL AND death_date <> ''");
        }
        if (!in_array('death_place', $columnNames, true)) {
            $this->pdo->exec("ALTER TABLE persons ADD COLUMN death_place TEXT NOT NULL DEFAULT ''");
        }
        if (!in_array('burial_place', $columnNames, true)) {
            $this->pdo->exec("ALTER TABLE persons ADD COLUMN burial_place TEXT NOT NULL DEFAULT ''");
        }

        if (!in_array('tree_id', $columnNames, true)) {
            $this->migrateTrees();
        }

        $accountCount = (int) $this->pdo->query('SELECT COUNT(*) FROM accounts')->fetchColumn();
        if ($accountCount === 0) {
            $legacyConfig = dirname($this->path) . '/auth.php';
            $legacyHash = is_file($legacyConfig) ? require $legacyConfig : '';
            if (!is_string($legacyHash) || password_get_info($legacyHash)['algoName'] === 'unknown') {
                throw new \RuntimeException('Не удалось создать начальную учётную запись администратора.');
            }
            $statement = $this->pdo->prepare(
                "INSERT INTO accounts (username, password_hash, role) VALUES ('admin', ?, 'admin')"
            );
            $statement->execute([$legacyHash]);
        }
    }

    private function migrateTrees(): void
    {
        // SQLite requires foreign keys to be disabled while adding a REFERENCES column with a non-null default.
        $this->pdo->exec('PRAGMA foreign_keys = OFF');
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec(
                <<<'SQL'
                CREATE TABLE IF NOT EXISTS trees (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    name TEXT NOT NULL,
                    owner_id INTEGER REFERENCES accounts(id) ON DELETE SET NULL,
                    visibility TEXT NOT NULL DEFAULT 'private' CHECK (visibility IN ('private', 'public')),
                    public_access TEXT NOT NULL DEFAULT 'read' CHECK (public_access IN ('read', 'write')),
                    main_branch_person_id INTEGER REFERENCES persons(id) ON DELETE SET NULL,
                    family_head_person_id INTEGER REFERENCES persons(id) ON DELETE SET NULL,
                    default_tree_view_mode TEXT NOT NULL DEFAULT 'compact' CHECK (default_tree_view_mode IN ('compact', 'unions')),
                    default_show_ghost_cards INTEGER NOT NULL DEFAULT 1 CHECK (default_show_ghost_cards IN (0, 1)),
                    default_tree_line_style TEXT NOT NULL DEFAULT 'orthogonal' CHECK (default_tree_line_style IN ('orthogonal', 'straight')),
                    default_free_layout_enabled INTEGER NOT NULL DEFAULT 0 CHECK (default_free_layout_enabled IN (0, 1))
                )
                SQL
            );
            $columns = array_column($this->pdo->query('PRAGMA table_info(persons)')->fetchAll(), 'name');
            if (!in_array('tree_id', $columns, true)) {
                $this->pdo->exec(
                    <<<'SQL'
                    INSERT INTO trees
                        (id, name, main_branch_person_id, family_head_person_id, default_tree_view_mode,
                         default_show_ghost_cards, default_tree_line_style, default_free_layout_enabled)
                    SELECT 1, 'Основное дерево', main_branch_person_id, family_head_person_id, default_tree_view_mode,
                           default_show_ghost_cards, default_tree_line_style, default_free_layout_enabled
                    FROM archive_settings WHERE id = 1;

                    ALTER TABLE persons ADD COLUMN tree_id INTEGER NOT NULL DEFAULT 1 REFERENCES trees(id);
                    CREATE INDEX idx_persons_tree ON persons(tree_id, birth_date);
                    ALTER TABLE accounts ADD COLUMN primary_tree_id INTEGER REFERENCES trees(id) ON DELETE SET NULL;

                    CREATE TABLE tree_members (
                        tree_id INTEGER NOT NULL REFERENCES trees(id) ON DELETE CASCADE,
                        account_id INTEGER NOT NULL REFERENCES accounts(id) ON DELETE CASCADE,
                        access TEXT NOT NULL CHECK (access IN ('read', 'write')),
                        PRIMARY KEY (tree_id, account_id)
                    );
                    CREATE INDEX idx_tree_members_account ON tree_members(account_id);

                    CREATE TABLE account_tree_people (
                        tree_id INTEGER NOT NULL REFERENCES trees(id) ON DELETE CASCADE,
                        account_id INTEGER NOT NULL REFERENCES accounts(id) ON DELETE CASCADE,
                        person_id INTEGER NOT NULL UNIQUE REFERENCES persons(id) ON DELETE CASCADE,
                        PRIMARY KEY (tree_id, account_id)
                    );
                    CREATE INDEX idx_account_tree_people_account ON account_tree_people(account_id);
                    INSERT INTO account_tree_people (tree_id, account_id, person_id)
                    SELECT 1, id, person_id FROM accounts WHERE person_id IS NOT NULL;
                    SQL
                );
            }
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            $this->pdo->rollBack();
            throw $exception;
        } finally {
            $this->pdo->exec('PRAGMA foreign_keys = ON');
        }
    }

    private function seed(): void
    {
        $count = (int) $this->pdo->query('SELECT COUNT(*) FROM persons')->fetchColumn();
        if ($count > 0) {
            return;
        }

        $this->pdo->beginTransaction();
        try {
            $insert = $this->pdo->prepare(
                'INSERT INTO persons
                (first_name, patronymic, last_name, maiden_name, gender, birth_date, death_date,
                 is_deceased, birth_place, occupation, bio, accent)
                VALUES (:first_name, :patronymic, :last_name, :maiden_name, :gender, :birth_date, :death_date,
                        :is_deceased, :birth_place, :occupation, :bio, :accent)'
            );

            $people = [
                ['Михаил', 'Волков', '', 'male', '1931-04-17', '2009-11-02', 'Ярославль', 'Инженер-конструктор', 'Любил столярное дело, шахматы и длинные семейные застолья.', 'amber'],
                ['Анна', 'Волкова', 'Соколова', 'female', '1934-09-08', '2018-01-24', 'Кострома', 'Учитель литературы', 'Собрала семейный архив писем и старых фотографий.', 'rose'],
                ['Николай', 'Орлов', '', 'male', '1929-02-11', '1997-07-16', 'Рыбинск', 'Врач', 'Работал участковым врачом более тридцати лет.', 'blue'],
                ['Вера', 'Орлова', 'Миронова', 'female', '1936-12-03', null, 'Ростов Великий', 'Библиотекарь', 'Хранительница семейных историй и рецептов.', 'lavender'],
                ['Алексей', 'Волков', '', 'male', '1957-06-21', null, 'Ярославль', 'Архитектор', 'Проектировал общественные пространства и загородные дома.', 'sage'],
                ['Елена', 'Волкова', 'Орлова', 'female', '1960-01-15', null, 'Рыбинск', 'Педиатр', 'Любит сад, путешествия и семейную фотографию.', 'rose'],
                ['Сергей', 'Волков', '', 'male', '1963-10-02', null, 'Ярославль', 'Геолог', 'Участник десятков экспедиций по северу России.', 'amber'],
                ['Марина', 'Волкова', 'Белова', 'female', '1965-05-19', null, 'Вологда', 'Переводчик', 'Переводит скандинавскую литературу и выращивает розы.', 'lavender'],
                ['Дмитрий', 'Волков', '', 'male', '1983-03-27', null, 'Москва', 'Программист', 'Создал цифровую версию семейного архива.', 'blue'],
                ['Ольга', 'Волкова', 'Лебедева', 'female', '1985-08-12', null, 'Москва', 'Дизайнер', 'Оформляет книги и реставрирует старые фотографии.', 'rose'],
                ['Ирина', 'Смирнова', 'Волкова', 'female', '1987-11-06', null, 'Москва', 'Музыкант', 'Преподаёт фортепиано и организует домашние концерты.', 'lavender'],
                ['Павел', 'Смирнов', '', 'male', '1984-07-29', null, 'Тула', 'Журналист', 'Автор документальных подкастов о малых городах.', 'sage'],
                ['Артём', 'Волков', '', 'male', '2010-02-18', null, 'Москва', 'Школьник', 'Увлекается робототехникой и баскетболом.', 'amber'],
                ['Софья', 'Волкова', '', 'female', '2014-09-30', null, 'Москва', 'Школьница', 'Рисует комиксы и изучает историю семьи.', 'rose'],
                ['Марк', 'Смирнов', '', 'male', '2016-05-04', null, 'Москва', 'Школьник', 'Коллекционирует камни из семейных путешествий.', 'blue'],
            ];

            $ids = [];
            foreach ($people as $person) {
                $insert->execute([
                    'first_name' => $person[0],
                    'patronymic' => '',
                    'last_name' => $person[1],
                    'maiden_name' => $person[2],
                    'gender' => $person[3],
                    'birth_date' => $person[4],
                    'death_date' => $person[5],
                    'is_deceased' => $person[5] !== null ? 1 : 0,
                    'birth_place' => $person[6],
                    'occupation' => $person[7],
                    'bio' => $person[8],
                    'accent' => $person[9],
                ]);
                $ids[] = (int) $this->pdo->lastInsertId();
            }

            $relation = $this->pdo->prepare(
                'INSERT INTO relationships (type, person1_id, person2_id) VALUES (?, ?, ?)'
            );
            foreach ([[0, 1], [2, 3], [4, 5], [6, 7], [8, 9], [10, 11]] as [$left, $right]) {
                $relation->execute(['spouse', $ids[$left], $ids[$right]]);
            }
            foreach ([
                [0, 4], [1, 4], [0, 6], [1, 6],
                [2, 5], [3, 5],
                [4, 8], [5, 8], [4, 10], [5, 10],
                [8, 12], [9, 12], [8, 13], [9, 13],
                [10, 14], [11, 14],
            ] as [$parent, $child]) {
                $relation->execute(['parent', $ids[$parent], $ids[$child]]);
            }

            $this->pdo->commit();
        } catch (\Throwable $exception) {
            $this->pdo->rollBack();
            throw $exception;
        }
    }
}
