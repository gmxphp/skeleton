<?php
/**
 * Copyright (C) 2026 Grand Media LLC. All rights reserved.
 *
 * This document is property of Grand Media LLC.
 * It is considered confidential and proprietary.
 *
 * This document may not be reproduced or transmitted in any form,
 * in whole or in part, without the express written permission of
 * Grand Media LLC.
 */


declare(strict_types=1);

namespace tests\gmx\e2e;

use RuntimeException;

/**
 * E2e control connection with transparent DML proxying.
 *
 * Reads stay local (READ UNCOMMITTED dirty read of the worker transaction).
 * Simple DML (insert/update/delete/DML runQuery) is transparently forwarded
 * to POST /_test/exec, i.e. executed on the worker connection INSIDE the
 * current test savepoint — so hybrid tests that call in-process services
 * (e.g. AuthService::generateJwtPair()) keep working without edits.
 *
 * The MySQL session stays server-side read-only: raw PDO / Eloquent writes
 * that bypass this wrapper are still rejected by the server.
 */
class WriteProxyTestDatabase extends ReadOnlyTestDatabase
{
    private const UNSUPPORTED_HINT =
    'This write operation is not supported by the e2e write-proxy. ' .
        'Use TestKitClient::exec() with an explicit SQL statement.';

    private ?string $lastProxiedInsertId = null;

    public function __construct(array $config, private readonly TestKitClient $client)
    {
        parent::__construct($config);
    }

    public function insert(string $table, array $data, bool $replace = false, bool $ignore = false): int
    {
        $columns = array_map(
            fn(string $c): string => $this->quoteIdent($c),
            array_keys($data)
        );

        $verb = $replace ? 'REPLACE' : ($ignore ? 'INSERT IGNORE' : 'INSERT');

        $sql = sprintf(
            '%s INTO %s (%s) VALUES (%s)',
            $verb,
            $this->quoteTable($table),
            implode(', ', $columns),
            rtrim(str_repeat('?, ', count($columns)), ', ')
        );

        return $this->proxyExec($sql, array_values($data));
    }

    public function update(string $table, array $values, array $where, string $clause = 'AND'): int
    {
        $set = [];
        $params = [];
        foreach ($values as $column => $value) {
            $set[] = $this->quoteIdent($column) . ' = ?';
            $params[] = $value;
        }

        [$whereSql, $whereParams] = $this->buildWhere($where, $clause);

        return $this->proxyExec(
            sprintf('UPDATE %s SET %s WHERE %s', $this->quoteTable($table), implode(', ', $set), $whereSql),
            array_merge($params, $whereParams)
        );
    }

    public function delete(string $table, array $where, string $clause = 'AND'): int
    {
        [$whereSql, $whereParams] = $this->buildWhere($where, $clause);

        return $this->proxyExec(
            sprintf('DELETE FROM %s WHERE %s', $this->quoteTable($table), $whereSql),
            $whereParams
        );
    }

    public function runQuery($query, ...$args): int
    {
        if (is_string($query) && preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $query) === 1) {
            return $this->proxyExec($query, $args);
        }
        // DDL and other non-proxyable statements fall through to the
        // parent guard (readable error) or execute locally if read-only safe.
        return parent::runQuery($query, ...$args);
    }

    public function lastInsertId(): string
    {
        if ($this->lastProxiedInsertId !== null) {
            return $this->lastProxiedInsertId;
        }
        return parent::lastInsertId(); // throws the fixture-references hint
    }

    public function upsert(string $table, array $values, array $update = []): int
    {
        throw new RuntimeException(self::UNSUPPORTED_HINT);
    }

    private function proxyExec(string $sql, array $params): int
    {
        foreach ($params as $i => $value) {
            if (is_array($value) || is_object($value)) {
                throw new RuntimeException(
                    "Write-proxy: parameter #$i is not a scalar. " . self::UNSUPPORTED_HINT
                );
            }
            if (is_string($value) && !mb_check_encoding($value, 'UTF-8')) {
                throw new RuntimeException(
                    "Write-proxy: parameter #$i contains binary data, which the /_test/exec " .
                        'JSON protocol cannot carry. Move this row into YAML fixtures ' .
                        "(x'...' literals are supported there)."
                );
            }
        }

        $result = $this->client->exec($sql, array_values($params));

        $this->lastProxiedInsertId = isset($result['last_insert_id']) && $result['last_insert_id'] !== null
            ? (string) $result['last_insert_id']
            : null;

        return (int) ($result['affected_rows'] ?? 0);
    }

    /**
     * @return array{0: string, 1: list<mixed>} [sql, params]
     */
    private function buildWhere(array $where, string $clause): array
    {
        $conditions = [];
        $params = [];

        foreach ($where as $column => $value) {
            $ident = $this->quoteIdent($column);
            if ($value === null) {
                $conditions[] = "$ident IS NULL";
            } elseif (is_array($value)) {
                $conditions[] = $ident . ' IN (' . rtrim(str_repeat('?, ', count($value)), ', ') . ')';
                array_push($params, ...array_values($value));
            } else {
                $conditions[] = "$ident = ?";
                $params[] = $value;
            }
        }

        return [implode(" $clause ", $conditions), $params];
    }

    private function quoteTable(string $table): string
    {
        return implode(
            '.',
            array_map(
                fn(string $part): string => $this->quoteIdent($part),
                explode('.', $table)
            )
        );
    }

    private function quoteIdent(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }
}
