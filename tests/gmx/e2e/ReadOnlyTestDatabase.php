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

use gmx\db\DatabaseManager;
use RuntimeException;

/**
 * PHPUnit control connection for e2e mode.
 *
 * Two layers of protection:
 *  1. Server-side: the MySQL session is switched to READ UNCOMMITTED
 *     (dirty read of the worker's uncommitted transaction) and to
 *     session-level read-only. This also covers the Eloquent path,
 *     which obtains the raw PDO and would bypass any PHP wrapper.
 *  2. PHP-side: DML methods throw a friendly hint immediately.
 *
 * Writing here would commit outside the worker transaction and poison
 * the fixture baseline — hence a hard invariant, not a recommendation.
 */
class ReadOnlyTestDatabase extends DatabaseManager
{
    private const WRITE_HINT =
    'The PHPUnit control connection is READ-ONLY in e2e mode. ' .
        'All writes must happen inside the worker transaction: ' .
        'use YAML fixtures or POST /_test/exec (TestKitClient::exec()).';

    private const LAST_INSERT_ID_HINT =
    'lastInsertId() is not available on the e2e control connection. ' .
        'Use fixture references returned by /_test/session/begin ' .
        '(getFixtureReference()) or the last_insert_id field from /_test/exec.';

    private const TRANSACTION_OPTIONS_HINT =
    'Isolation and snapshots are owned by the worker. ' .
        'Transaction options are not supported on the e2e control connection; ' .
        'use POST /_test/tx/begin and POST /_test/tx/rollback for test isolation.';

    private const DML_PATTERN =
    '/^\s*(?:INSERT|UPDATE|DELETE|REPLACE|CREATE|ALTER|DROP|TRUNCATE|RENAME|LOAD|CALL|LOCK|UNLOCK|GRANT|REVOKE)\b/i';

    public function __construct(array $config)
    {
        parent::__construct($config, false);

        // Dirty read of the worker's uncommitted data; SELECT takes no row locks.
        parent::runQuery('SET SESSION TRANSACTION ISOLATION LEVEL READ UNCOMMITTED');
        // Server-enforced read-only: covers raw PDO / Eloquent as well.
        parent::runQuery('SET SESSION transaction_read_only = 1');
    }

    public function insert(string $table, array $data, bool $replace = false, bool $ignore = false): int
    {
        throw new RuntimeException(self::WRITE_HINT);
    }

    public function insertBulk(
        string $table,
        array $rows,
        bool $replace = false,
        bool $ignore = false,
        int $batchSize = 1000
    ): int {
        throw new RuntimeException(self::WRITE_HINT);
    }

    public function upsert(string $table, array $values, array $update = []): int
    {
        throw new RuntimeException(self::WRITE_HINT);
    }

    public function upsertBulk(string $table, array $rows, array $updateColumns = [], int $batchSize = 1000): int
    {
        throw new RuntimeException(self::WRITE_HINT);
    }

    public function update(string $table, array $values, array $where, string $clause = 'AND'): int
    {
        throw new RuntimeException(self::WRITE_HINT);
    }

    public function delete(string $table, array $where, string $clause = 'AND'): int
    {
        throw new RuntimeException(self::WRITE_HINT);
    }

    public function runQuery($query, ...$args): int
    {
        if (is_string($query) && preg_match(self::DML_PATTERN, $query) === 1) {
            throw new RuntimeException(self::WRITE_HINT);
        }
        return parent::runQuery($query, ...$args);
    }

    public function lastInsertId(): string
    {
        throw new RuntimeException(self::LAST_INSERT_ID_HINT);
    }

    /**
     * Local transactions are meaningless on the control connection:
     * isolation is owned by the worker (tx/begin + tx/rollback).
     * No-ops keep the base test lifecycle (setUp/tearDown) unchanged.
     */
    public function beginTransaction(array $options = []): bool
    {
        if ($options !== []) {
            throw new RuntimeException(self::TRANSACTION_OPTIONS_HINT);
        }

        return true;
    }

    public function endTransaction(): bool
    {
        return true;
    }

    public function cancelTransaction(bool $force = false): bool
    {
        return true;
    }

    public function transaction(callable $callback, array $options = []): mixed
    {
        if ($options !== []) {
            throw new RuntimeException(self::TRANSACTION_OPTIONS_HINT);
        }

        // Read-only callbacks are allowed; any write inside will hit
        // the server-side read-only guard or a DML override above.
        return $callback($this);
    }
}
