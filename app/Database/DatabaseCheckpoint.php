<?php

namespace App\Database;

use App\Instance\Settings;
use Illuminate\Database\Connection;
use RuntimeException;

final class DatabaseCheckpoint
{
    public const MIGRATION = '2026_12_01_000001_adopt_plane_checkpoint';

    /** Inspect the current database without creating the Laravel migration repository. */
    public function inspect(Connection $db): string
    {
        if ($db->getDriverName() === 'sqlite') {
            return $this->sqlite($db);
        }
        if ($db->getDriverName() !== 'pgsql') {
            throw new RuntimeException('Backtask requires SQLite or PostgreSQL.');
        }
        $reference = json_decode(file_get_contents(database_path('baseline/checkpoint.json')), true, flags: JSON_THROW_ON_ERROR);
        $objects = array_column($db->select(file_get_contents(database_path('baseline/catalog.sql'))), 'fingerprint', 'name');
        $ledger = isset($objects['laravel_admin_migrations']) ? 'laravel_admin_migrations' : 'migrations';
        $ledgerDefinitions = $ledger === 'migrations' ? $reference['laravel_ledger'] : array_intersect_key(
            $reference['pilot'], array_flip([$ledger, $ledger.'_id_seq']));
        $migrations = [];
        if (isset($objects[$ledger])) {
            $this->matchDefinitions([$ledger => $ledgerDefinitions[$ledger]], [$ledger => $objects[$ledger]]);
            $migrations = $db->table($ledger)->orderBy('migration')->pluck('migration')->all();
            if (count($migrations) !== count(array_unique($migrations))) {
                throw new RuntimeException('Duplicate entries in the Laravel migration history. Restore a matching backup.');
            }
        }
        $managed = in_array(self::MIGRATION, $migrations, true);
        $native = $managed ? array_intersect_key($reference['native'], array_flip($migrations)) : [];
        $pilotHistory = array_values(array_diff($migrations, [self::MIGRATION], array_keys($native)));
        $validPrefix = $managed && $pilotHistory === array_slice($reference['pilot_migrations'], 0, count($pilotHistory));
        if ($pilotHistory !== [] && $pilotHistory !== $reference['pilot_migrations'] && !$validPrefix) {
            throw new RuntimeException('Unrecognized Laravel migration history. Restore the documented pilot checkpoint.');
        }

        $expected = [];
        foreach ($pilotHistory as $migration) {
            $expected = array_replace($expected, $reference['pilot_steps'][$migration]);
        }
        ksort($native);
        foreach ($native as $definitions) {
            $expected = array_replace($expected, $definitions);
        }
        // Laravel may already have prepared its empty ledger and its sequence.
        unset($expected['laravel_admin_migrations'], $expected['laravel_admin_migrations_id_seq']);
        if (isset($objects[$ledger])) {
            $expected += $ledgerDefinitions;
        }
        $hasDomain = isset($objects['django_migrations']);
        if ($hasDomain) {
            $expected += $reference['domain'];
        }
        $this->matchDefinitions($expected, $objects);
        if (!$hasDomain) {
            if ($managed || $pilotHistory) {
                throw new RuntimeException('The domain schema is missing from the installed database.');
            }
            return 'fresh';
        }
        $history = $db->table('django_migrations')->selectRaw("app || '.' || name AS migration")->pluck('migration')->all();
        sort($history, SORT_STRING);
        $expectedHistory = $reference['django_migrations'];
        sort($expectedHistory, SORT_STRING);
        if ($history !== $expectedHistory) {
            throw new RuntimeException('Unrecognized Django migration history. Restore the db.0126 and license.0007 checkpoint.');
        }

        return $managed ? 'native' : ($pilotHistory ? 'auth-pilot' : 'legacy');
    }

    public function authorizeMigration(Connection $db): string
    {
        $state = $this->inspect($db);
        if (!in_array($state, ['legacy', 'auth-pilot'], true)) {
            return $state;
        }
        if (!config('plane.adopt_database')) {
            throw new RuntimeException('Run plane:database-preflight on a restored copy, then opt in with PLANE_ADOPT_DATABASE=true.');
        }
        foreach ($db->table('instance_configurations')->where('is_encrypted', true)->whereNotNull('value')
            ->where('value', '!=', '')->select(['key', 'value'])->cursor() as $setting) {
            if (!config('plane_mail.django_key')) {
                throw new RuntimeException('Set SECRET_KEY to the original installation value before adopting encrypted settings.');
            }
            Settings::decrypt($setting->value);
        }
        return $state;
    }

    private function sqlite(Connection $db): string
    {
        $objects = $db->table('sqlite_schema')->whereRaw("substr(name, 1, 7) <> 'sqlite_'")->pluck('sql', 'name')->all();
        if (isset($objects['migrations'], $objects['laravel_admin_migrations'])) {
            throw new RuntimeException('The SQLite database contains two migration histories.');
        }
        $ledger = isset($objects['laravel_admin_migrations']) ? 'laravel_admin_migrations' : 'migrations';
        $history = isset($objects[$ledger]) ? $db->table($ledger)->orderBy('id')->pluck('migration')->all() : [];
        if (!$history && !array_diff_key($objects, [$ledger => true])) {
            return 'fresh';
        }
        if (($history[0] ?? null) !== self::MIGRATION) {
            throw new RuntimeException('The SQLite file already contains an unrecognized installation. Choose an empty file.');
        }
        $files = array_merge(glob(database_path('migrations/*.php')), glob(database_path('native-migrations/*.php')));
        $known = array_map(static fn ($file) => basename($file, '.php'), $files);
        if (array_diff($history, $known) || count($history) !== count(array_unique($history))) {
            throw new RuntimeException('Unrecognized SQLite migration history. Restore a matching checkout and backup.');
        }
        preg_match_all('/^(CREATE (?:TABLE|(?:UNIQUE )?INDEX) (\w+) .*?);$/ms', file_get_contents(database_path('baseline/sqlite.sql')), $definitions, PREG_SET_ORDER);
        $changes = json_decode(file_get_contents(database_path('baseline/sqlite-migrations.json')), true, flags: JSON_THROW_ON_ERROR);
        $expected = [];
        foreach ($definitions as [, $sql, $name]) {
            $expected[$name] = hash('sha256', $sql);
        }
        foreach ($history as $migration) {
            $definitions = $changes[$migration] ?? [];
            if ($migration === '2026_12_03_000028_index_sqlite_attachment_trigrams' &&
                isset($objects['plane_attachment_search_capabilities']) &&
                $db->table('plane_attachment_search_capabilities')->pluck('trigram')->all() === [0]) {
                // A host without contentless-delete FTS installs only its recorded capability.
                $capability = ['plane_attachment_search_capabilities'=>true];
                if (array_intersect_key($objects,array_diff_key($definitions,$capability))) {
                    throw new RuntimeException('The optional SQLite attachment search index is partially installed.');
                }
                $definitions = array_intersect_key($definitions, $capability);
            }
            $expected = array_replace($expected, $definitions);
        }
        foreach ($expected as $name => $digest) {
            $actual = isset($objects[$name]) ? hash('sha256', $objects[$name]) : null;
            // The first local Wiki migration created the same five foreign keys inline.
            // SQLite later renders their order and implicit NO ACTION clauses differently during a rebuild.
            if ($name === 'backtask_wiki_pages' && $actual === 'f96840132db18023f12faebe17e5a5dc7a5915c42fbbf8fab038d2f950c2d481' && $digest === '00bcecf785625f55c90fc62e78592fd1b02b9b089f30f4a089785da561e81b94') continue;
            if ($actual !== $digest) {
                throw new RuntimeException('The SQLite definition of '.$name.' differs from the installation baseline.');
            }
        }
        return 'native';
    }

    private function matchDefinitions(array $expected, array $actual): void
    {
        $different = array_unique(array_merge(array_keys(array_diff_assoc($expected, $actual)),
            array_keys(array_diff_assoc($actual, $expected))));
        if ($different) {
            throw new RuntimeException('PostgreSQL schema differs from the checkpoint: '.implode(', ', $different));
        }
    }
}
