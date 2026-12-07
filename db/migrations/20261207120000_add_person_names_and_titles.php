<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddPersonNamesAndTitles extends AbstractMigration
{
    public function change(): void
    {
        $this->table('person_alternate_names')
            ->addColumn('person_id', 'integer')
            ->addColumn('name', 'string', ['limit' => 160])
            ->addColumn('kind', 'string', ['limit' => 16, 'default' => 'other'])
            ->addIndex(['person_id'])
            ->addForeignKey('person_id', 'persons', 'id', ['delete' => 'CASCADE'])
            ->create();

        $this->table('person_titles')
            ->addColumn('person_id', 'integer')
            ->addColumn('name', 'string', ['limit' => 160])
            ->addColumn('granted_on', 'string', ['limit' => 10, 'null' => true])
            ->addColumn('revoked_on', 'string', ['limit' => 10, 'null' => true])
            ->addColumn('grant_place', 'string', ['limit' => 160, 'default' => ''])
            ->addColumn('granted_by', 'string', ['limit' => 160, 'default' => ''])
            ->addIndex(['person_id'])
            ->addForeignKey('person_id', 'persons', 'id', ['delete' => 'CASCADE'])
            ->create();
    }
}
