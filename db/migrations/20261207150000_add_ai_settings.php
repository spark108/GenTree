<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddAiSettings extends AbstractMigration
{
    public function change(): void
    {
        $this->table('archive_settings')
            ->addColumn('ai_endpoint', 'text', ['default' => ''])
            ->addColumn('ai_model', 'text', ['default' => ''])
            ->addColumn('ai_api_key', 'text', ['default' => ''])
            ->addColumn('ai_search_url', 'text', ['default' => ''])
            ->update();
    }
}
