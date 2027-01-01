<?php

namespace Tests\Feature\Announcements;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

trait ChecksAnnouncementDatabase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing') && ! app()->configurationIsCached(),
            'Announcement tests require the uncached testing environment.');

        $config = config('database.connections.sqlite');
        $this->assertTrue(config('database.default') === 'sqlite'
            && ($config['driver'] ?? null) === 'sqlite'
            && ($config['database'] ?? null) === ':memory:'
            && in_array($config['url'] ?? null, [null, ''], true)
            && ! isset($config['read']) && ! isset($config['write']),
            'Announcement tests require plain SQLite :memory: before refreshing the database.');

        $connection = DB::connection();
        $this->assertTrue($connection->getDriverName() === 'sqlite' && $connection->getDatabaseName() === ':memory:'
            && $connection->selectOne("select file from pragma_database_list where name = 'main'", [], false)?->file === '',
            'Resolved announcement test connection is not SQLite :memory:.');
    }
}
