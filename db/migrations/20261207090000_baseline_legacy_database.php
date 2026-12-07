<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;
use Phinx\Migration\IrreversibleMigrationException;

final class BaselineLegacyDatabase extends AbstractMigration
{
    private bool $hasTreeSchema;

    public function preFlightCheck(): void
    {
        parent::preFlightCheck();
        $this->hasTreeSchema = $this->hasTable('persons') && $this->table('persons')->hasColumn('tree_id');
        if ($this->isMigratingUp() && !$this->hasTreeSchema) {
            // SQLite only permits adding a REFERENCES column with a non-null default while enforcement is off.
            $this->execute('PRAGMA foreign_keys = OFF');
        }
    }

    public function up(): void
    {
        if (!$this->hasTreeSchema) {
            $this->createCoreSchema();
            $this->upgradeLegacySchema();
            $this->addTrees();
        }

        foreach (['persons', 'relationships', 'accounts', 'archive_settings', 'tree_card_positions',
                  'trees', 'tree_members', 'account_tree_people'] as $table) {
            if (!$this->hasTable($table)) {
                throw new RuntimeException('Неполная схема GenTree. Отсутствует таблица ' . $table . '.');
            }
        }
        if (!$this->table('accounts')->hasColumn('primary_tree_id')
            || !$this->fetchRow('SELECT id FROM archive_settings WHERE id = 1')
            || !$this->fetchRow('SELECT id FROM trees WHERE id = 1')) {
            throw new RuntimeException('Неполная схема GenTree. Не найдены настройки или исходное дерево архива.');
        }
        if ($this->fetchAll('PRAGMA foreign_key_check')) {
            throw new RuntimeException('Нарушена целостность связей базы GenTree.');
        }

        $this->bootstrapAdministrator();
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Для возврата к состоянию до Phinx восстановите резервную копию базы.');
    }

    private function createCoreSchema(): void
    {
        $this->execute(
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
    }

    private function upgradeLegacySchema(): void
    {
        $this->addMissingColumns('accounts', [
            'tree_view_mode' => "TEXT NULL CHECK (tree_view_mode IN ('compact', 'unions'))",
            'show_ghost_cards' => 'INTEGER NULL CHECK (show_ghost_cards IN (0, 1))',
            'tree_line_style' => "TEXT NULL CHECK (tree_line_style IN ('orthogonal', 'straight'))",
            'free_layout_enabled' => 'INTEGER NULL CHECK (free_layout_enabled IN (0, 1))',
            'alathea_subject' => 'TEXT NULL',
            'alathea_email' => "TEXT NOT NULL DEFAULT ''",
            'alathea_name' => "TEXT NOT NULL DEFAULT ''",
        ]);
        $this->execute(
            'CREATE UNIQUE INDEX IF NOT EXISTS idx_accounts_alathea_subject ON accounts(alathea_subject)
             WHERE alathea_subject IS NOT NULL'
        );
        $this->addMissingColumns('archive_settings', [
            'default_tree_view_mode' => "TEXT NOT NULL DEFAULT 'compact' CHECK (default_tree_view_mode IN ('compact', 'unions'))",
            'default_show_ghost_cards' => 'INTEGER NOT NULL DEFAULT 1 CHECK (default_show_ghost_cards IN (0, 1))',
            'default_tree_line_style' => "TEXT NOT NULL DEFAULT 'orthogonal' CHECK (default_tree_line_style IN ('orthogonal', 'straight'))",
            'default_free_layout_enabled' => 'INTEGER NOT NULL DEFAULT 0 CHECK (default_free_layout_enabled IN (0, 1))',
            'alathea_client_id' => "TEXT NOT NULL DEFAULT ''",
            'alathea_client_secret' => "TEXT NOT NULL DEFAULT ''",
        ]);

        if ($this->table('tree_card_positions')->hasColumn('account_id')) {
            $this->execute(
                <<<'SQL'
                CREATE TABLE tree_card_positions_shared (
                    person_id INTEGER PRIMARY KEY,
                    x REAL NOT NULL,
                    y REAL NOT NULL,
                    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (person_id) REFERENCES persons(id) ON DELETE CASCADE
                );
                INSERT INTO tree_card_positions_shared (person_id, x, y, updated_at)
                SELECT person_id, x, y, MAX(updated_at) FROM tree_card_positions GROUP BY person_id;
                DROP TABLE tree_card_positions;
                ALTER TABLE tree_card_positions_shared RENAME TO tree_card_positions;
                SQL
            );
        }

        $added = $this->addMissingColumns('persons', [
            'photo_path' => "TEXT NOT NULL DEFAULT ''",
            'photo_original_path' => "TEXT NOT NULL DEFAULT ''",
            'patronymic' => "TEXT NOT NULL DEFAULT ''",
            'is_deceased' => 'INTEGER NOT NULL DEFAULT 0',
            'death_place' => "TEXT NOT NULL DEFAULT ''",
            'burial_place' => "TEXT NOT NULL DEFAULT ''",
        ]);
        if (in_array('photo_original_path', $added, true)) {
            $this->execute("UPDATE persons SET photo_original_path = photo_path WHERE photo_path <> ''");
        }
        if (in_array('is_deceased', $added, true)) {
            $this->execute("UPDATE persons SET is_deceased = 1 WHERE death_date IS NOT NULL AND death_date <> ''");
        }
    }

    /** @return list<string> */
    private function addMissingColumns(string $table, array $definitions): array
    {
        $columns = array_column($this->fetchAll('PRAGMA table_info(' . $table . ')'), 'name');
        $added = array_diff_key($definitions, array_flip($columns));
        foreach ($added as $name => $definition) {
            $this->execute("ALTER TABLE {$table} ADD COLUMN {$name} {$definition}");
        }
        return array_keys($added);
    }

    private function addTrees(): void
    {
        $this->execute(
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
            );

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

    private function bootstrapAdministrator(): void
    {
        if ($this->fetchRow('SELECT 1 FROM accounts LIMIT 1')) {
            return;
        }

        $legacyConfig = dirname($this->getAdapter()->getOption('name')) . '/auth.php';
        if (is_file($legacyConfig)) {
            $hash = require $legacyConfig;
            if (!is_string($hash) || password_get_info($hash)['algoName'] === 'unknown') {
                throw new RuntimeException('Файл auth.php не содержит действительный хеш пароля.');
            }
        } else {
            $password = getenv('GENTREE_ADMIN_PASSWORD');
            if (!is_string($password) || strlen($password) < 10) {
                throw new RuntimeException('Для новой базы задайте GENTREE_ADMIN_PASSWORD длиной от 10 байт.');
            }
            $hash = password_hash($password, PASSWORD_DEFAULT);
        }

        $this->execute("INSERT INTO accounts (username, password_hash, role) VALUES ('admin', ?, 'admin')", [$hash]);
    }
}
