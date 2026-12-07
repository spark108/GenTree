<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddImmichSettings extends AbstractMigration
{
    public function change(): void
    {
        $this->table('archive_settings')
            ->addColumn('immich_url', 'text', ['default' => ''])
            ->update();
        $this->table('accounts')
            ->addColumn('immich_key_url', 'text', ['default' => ''])
            ->addColumn('immich_api_key', 'text', ['default' => ''])
            ->update();
    }
}
