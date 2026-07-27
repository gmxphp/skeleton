<?php
/**
 * Copyright (C) 2026 Grand Media LLC. All rights reserved.
 *
 * This document is property of Grand Media LLC.
 * It is a considered confidential and proprietary.
 *
 * This document may not be reproduced or transmitted in any form,
 * in whole or in part, without the express written permission of
 * Grand Media LLC.
 */


declare(strict_types=1);

namespace tests\gmx\dataset;

use gmx\db\DatabaseManager;
use RuntimeException;
use Throwable;

/**
 * Loads the same SQL/YAML datasets as the local PHPUnit test kit.
 */
final class FixtureLoader
{
    private const DEFAULT_DATABASE_ALIAS = 'main';

    /** @var array<string, array<string, string>> */
    private array $references = [];

    /** @var array<string, array<string, array<string, mixed>>> */
    private array $fixtureData = [];

    public function __construct(
        private DatabaseManager $db,
        private SqlStatementParser $sqlParser
    ) {}

    /**
     * Apply trusted DDL files before the fixture transaction starts.
     */
    public function applySchema(string $modulePath): void
    {
        $directory = $modulePath . '/tests/dataset/sql';
        foreach ($this->getSortedFiles($directory, 'sql') as $path) {
            $contents = file_get_contents($path);
            if ($contents === false) {
                throw new RuntimeException("Unable to read SQL file '" . basename($path) . "'");
            }

            $statements = $this->sqlParser->split($contents);
            $this->assertSchemaStatements($statements, basename($path));

            try {
                foreach ($statements as $statement) {
                    $this->db->superQuery($statement);
                }
            } catch (Throwable $e) {
                throw new RuntimeException(
                    "Error executing SQL file '" . basename($path) . "': " . $e->getMessage(),
                    0,
                    $e
                );
            }
        }
    }

    /**
     * @return array{
     *     references: array<string, array<string, string>>,
     *     fixture_data: array<string, array<string, array<string, mixed>>>
     * }
     */
    public function loadFixtures(string $modulePath): array
    {
        $this->references = [];
        $this->fixtureData = [];

        $directory = $modulePath . '/tests/dataset/fixtures';
        foreach ($this->getSortedFiles($directory, 'yml') as $path) {
            $this->executeFixtureFile($path);
        }

        return [
            'references' => $this->references,
            'fixture_data' => $this->fixtureData,
        ];
    }

    private function executeFixtureFile(string $path): void
    {
        $filename = basename($path);
        $data = yaml_parse_file($path);
        if (!is_array($data)) {
            throw new RuntimeException("Error executing fixture file '$filename': invalid YAML document");
        }

        $database = $data['__database__'] ?? $this->db->resolveDatabaseName(self::DEFAULT_DATABASE_ALIAS);
        unset($data['__database__']);

        if (!is_string($database) || $database === '') {
            throw new RuntimeException("Error executing fixture file '$filename': database is not configured");
        }

        foreach ($data as $tableName => $rows) {
            if (!is_string($tableName) || !is_array($rows)) {
                throw new RuntimeException("Error executing fixture file '$filename': invalid table dataset");
            }

            try {
                $resolvedRows = $this->resolveReferences($rows);
                $this->insertDataIntoTable($tableName, $resolvedRows, $database);
            } catch (Throwable $e) {
                throw new RuntimeException(
                    "Error executing fixture file '$filename', table '$tableName': " . $e->getMessage(),
                    0,
                    $e
                );
            }
        }
    }

    /**
     * @param array<int|string, mixed> $data
     * @return array<int|string, mixed>
     */
    private function resolveReferences(array $data): array
    {
        array_walk_recursive($data, function (mixed &$value): void {
            if (!is_string($value)) {
                return;
            }

            if (preg_match('/^@([^.]+)\.(.+)$/', $value, $matches) === 1) {
                $table = $matches[1];
                $key = $matches[2];
                if (isset($this->references[$table][$key])) {
                    $value = $this->references[$table][$key];
                }
                return;
            }

            if (preg_match("/^x'([0-9a-fA-F]+)'$/", $value, $matches) !== 1) {
                return;
            }

            $binary = hex2bin($matches[1]);
            if ($binary === false) {
                throw new RuntimeException('Fixture contains an invalid binary literal');
            }
            $value = $binary;
        });

        return $data;
    }

    /**
     * @param array<int|string, mixed> $rows
     */
    private function insertDataIntoTable(string $tableName, array $rows, string $database): void
    {
        $qualifiedTable = $this->quoteIdentifier($database) . '.' . $this->quoteIdentifier($tableName);

        foreach ($rows as $key => $row) {
            if (!is_array($row)) {
                throw new RuntimeException("Fixture row '$key' must be an object");
            }

            $this->db->insert($qualifiedTable, $row);
            if (is_string($key) && !is_numeric($key)) {
                $this->references[$tableName][$key] = $this->db->lastInsertId();
                $this->fixtureData[$tableName][$key] = $row;
            }
        }
    }

    /**
     * @return list<string>
     */
    private function getSortedFiles(string $directory, string $extension): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $files = glob($directory . '/*.' . $extension);
        if ($files === false) {
            return [];
        }

        sort($files, SORT_STRING);
        return $files;
    }

    /**
     * @param list<string> $statements
     */
    private function assertSchemaStatements(array $statements, string $filename): void
    {
        foreach ($statements as $statement) {
            if (preg_match('/^\s*(CREATE|DROP|ALTER|TRUNCATE|USE|SET|SHOW)\b/i', $statement) === 1) {
                continue;
            }

            throw new RuntimeException(
                "SQL file '$filename' contains DML operations. Use YAML fixtures for data."
            );
        }
    }

    private function quoteIdentifier(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }
}
