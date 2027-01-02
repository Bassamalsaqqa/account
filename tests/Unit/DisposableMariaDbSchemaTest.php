<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Tests\Support\DisposableMariaDbSchema;

final class DisposableMariaDbSchemaTest extends TestCase
{
    public function test_failed_drop_keeps_only_the_original_proof_until_a_successful_retry(): void
    {
        $schema = new DisposableMariaDbSchema;
        $name = DisposableMariaDbSchema::generateSafeName();
        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->exactly(2))->method('exec')->with("DROP DATABASE `{$name}`")
            ->willReturnOnConsecutiveCalls($this->throwException(new PDOException('Connection lost')), 0);
        $script = tempnam(sys_get_temp_dir(), 'p8_test_');
        self::assertIsString($script);
        foreach ([
            'adminPdo' => $pdo, 'settings' => ['HOST' => '127.0.0.1', 'PORT' => '3342', 'USERNAME' => 'test', 'PASSWORD' => ''],
            'schemaName' => $name, 'owned' => true, 'tempFiles' => [$script],
        ] as $key => $value) {
            (new ReflectionProperty($schema, $key))->setValue($schema, $value);
        }
        $environment = $schema->environment();
        $path = $environment['PHASE8_DISPOSABLE_DB_PROOF'];
        try {
            $schema->drop();
            self::fail('The original failure must reach the caller.');
        } catch (PDOException $e) {
            self::assertSame('Connection lost', $e->getMessage());
        }
        self::assertTrue($schema->isOwned());
        self::assertFileDoesNotExist($script);
        self::assertFileExists($path);
        self::assertSame(0600, fileperms($path) & 0777);
        $proof = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($name, $proof['schema']);
        self::assertTrue(hash_equals($environment['PHASE8_DISPOSABLE_DB_NONCE'], $proof['nonce']));
        self::assertSame($path, $schema->environment()['PHASE8_DISPOSABLE_DB_PROOF']);

        $schema->drop();
        self::assertFalse($schema->isOwned());
        self::assertFileDoesNotExist($path);
        $schema->drop();
    }

    public function test_file_cleanup_retries_without_repeating_a_successful_drop(): void
    {
        $schema = new DisposableMariaDbSchema;
        $name = DisposableMariaDbSchema::generateSafeName();
        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->once())->method('exec')->with("DROP DATABASE `{$name}`")->willReturn(0);
        $path = sys_get_temp_dir().'/p8_test_'.bin2hex(random_bytes(16));
        self::assertTrue(mkdir($path, 0700));
        try {
            foreach ([
                'adminPdo' => $pdo, 'settings' => ['HOST' => '127.0.0.1'],
                'schemaName' => $name, 'owned' => true, 'tempFiles' => [$path],
            ] as $key => $value) {
                (new ReflectionProperty($schema, $key))->setValue($schema, $value);
            }
            try {
                $schema->drop();
                self::fail('A directory cannot be unlinked as a file.');
            } catch (RuntimeException $e) {
                self::assertSame('Disposable file cleanup failed.', $e->getMessage());
            }
            self::assertFalse($schema->isOwned());
            self::assertSame([$path], (new ReflectionProperty($schema, 'tempFiles'))->getValue($schema));
        } finally {
            rmdir($path);
        }
        $schema->drop();
        self::assertSame([], (new ReflectionProperty($schema, 'tempFiles'))->getValue($schema));
    }
}
