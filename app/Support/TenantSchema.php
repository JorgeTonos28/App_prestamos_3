<?php

namespace App\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class TenantSchema
{
    public static function ensureUnique(string $table, array $columns): void
    {
        if (!Schema::hasIndex($table, $columns, 'unique')) {
            Schema::table($table, fn (Blueprint $b) => $b->unique($columns));
        }
    }

    public static function ensureForeign(string $table, array $columns, string $parent, array $references, string $name): void
    {
        foreach (Schema::getForeignKeys($table) as $foreign) {
            if ($foreign['columns'] !== $columns) continue;
            if ($foreign['foreign_table'] !== $parent || $foreign['foreign_columns'] !== $references
                || !in_array(strtolower($foreign['on_delete']), ['restrict', 'no action'], true)) {
                throw new RuntimeException('Unexpected foreign key on '.$table);
            }
            return;
        }
        Schema::table($table, fn (Blueprint $b) => $b->foreign($columns, $name)
            ->references($references)->on($parent)->restrictOnDelete());
    }

    public static function nullable(string $table, string $column): bool
    {
        foreach (Schema::getColumns($table) as $definition) {
            if ($definition['name'] === $column) return (bool) $definition['nullable'];
        }
        throw new RuntimeException('Missing column on '.$table);
    }
}