<?php

declare(strict_types=1);

namespace Tests\Unit\Assistant;

use App\Support\Assistant\AssistantSchema;
use PHPUnit\Framework\TestCase;

final class AssistantSchemaInventoryTest extends TestCase
{
    public function test_new_assistant_migrations_cannot_silently_escape_the_release_inventory(): void
    {
        $migrations = [];
        $tables = [];
        foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
            $source = file_get_contents($file);
            if (str_contains(basename($file), 'assistant') || str_contains($source, 'assistant_')) {
                $migrations[] = basename($file, '.php');
                preg_match_all('/Schema::create\([\'"]([^\'"]+)/', $source, $matches);
                array_push($tables, ...$matches[1]);
            }
        }

        self::assertSame($migrations, AssistantSchema::MIGRATIONS);
        self::assertEqualsCanonicalizing($tables, array_keys(AssistantSchema::TABLES));
    }
}
