<?php

namespace Tests;

trait UsesWordPressAudit
{
    protected function isolateWordPressAudit(): void
    {
        config([
            'database.default' => 'audit_test',
            'database.connections.audit_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        require_once database_path('migrations/2026_12_27_064500_create_wordpress_updates_table.php');
        (new \CreateWordpressUpdatesTable())->up();
    }
}
