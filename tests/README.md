# GMX Test Kit

**Unified Integration Testing Kit with Mock and End-to-End Execution Modes**

A single test kit supporting two integration test execution modes. Switch between them using one environment variable—no test changes required.

## 🚀 Execution Modes

| | Mock (default) | E2E |
|---|---|---|
| **Transport** | In-process (`executeRoute()`) | Real HTTP requests to a FrankenPHP worker |
| **Fixtures** | Loaded locally | Loaded by the worker |
| **Test isolation** | Local transaction | Savepoint within the worker transaction (`/_test/tx/*`) |
| **PHPUnit database connection** | Full read/write access | **Read-only** control connection (`READ UNCOMMITTED`) |

## ▶️ Running Tests

### Mock Mode

No environment variables are required:

```bash
vendor/bin/phpunit
```

### E2E Mode

```bash
export GMX_TESTING_MODE=e2e
export GMX_TESTING_BASE_URL=http://127.0.0.1:8080/v1
export GMX_TEST_KIT_SECRET=<secret>

vendor/bin/phpunit
```

### E2E Environment Requirements

The following must be configured by DevOps:

- The FrankenPHP worker must be running with `GMX_TEST_KIT_ENABLED=true` and the same secret.
- `num_threads` must be set to `1`.
- The worker request limit must exceed the total number of requests in the test suite.
- The worker’s test database configuration must match `config/tests.yml`.
- All test database migrations must be applied before PHPUnit starts.
- Tests must run strictly sequentially. ParaTest and any other form of parallel execution are prohibited.

## 🛡️ Invariants

- The public test contract is identical in both modes:
  - `mockHttpTransaction()`
  - `HttpTransactionBuilder`
  - `capturedStatus`
  - `capturedDataParsedJson()`
  - `getFixtureReference()`
  - `getFixtureData()`
  - `assertException()`

- In E2E mode, all database writes must be performed inside the worker transaction using:
  - YAML fixtures; or
  - `TestKitClient::exec()` via `POST /_test/exec`.

- In E2E mode, database assertions such as `db()->get()` and `selectOne()` can read the worker’s uncommitted data through `READ UNCOMMITTED`. These assertions must be executed after the HTTP request has completed.

- Unit tests based on `AbstractBaseTestCase` do not depend on the selected mode. They continue to use a local writable database with transactional isolation.

- Graceful degradation is prohibited. Any control protocol error must immediately fail the entire test suite.

## ⚠️ Common E2E Errors

| Symptom | Cause | Resolution |
|---|---|---|
| `SESSION_MISMATCH (worker was restarted?)` | The worker restarted during the test run | Fatal error. Check the worker’s request limit and memory usage, then restart the suite. |
| `TRANSACTION_RECOVERY_FAILED` | Business logic corrupted or terminated the outer transaction | Restart the worker and investigate the affected test. |
| `The PHPUnit control connection is READ-ONLY...` | The test attempted to write directly to the database instead of using the worker | Move the write operation to fixtures or `/_test/exec`. |
| MySQL read-only error from Eloquent or raw PDO | A database write bypassed the PHP wrapper | Move the write operation to fixtures or `/_test/exec`. |
| `lastInsertId() is not available...` | The ID was requested from the read-only control connection | Use `getFixtureReference()` or obtain `last_insert_id` from `/_test/exec`. |
| `INVALID_TEST_SECRET` or `NOT_FOUND` on `/_test/*` | The secret does not match, or the test kit module is disabled | Verify `GMX_TEST_KIT_SECRET` and `GMX_TEST_KIT_ENABLED`. |
| Timeout identifying a specific endpoint | The worker is unavailable or has stopped responding | Check the worker and the `GMX_TESTING_HTTP_TIMEOUT` setting. |
| `TRANSACTION_RECOVERY_FAILED` on `session/end` | The worker cleaned up the connection, but protected transaction corruption had already been detected | Fatal error. Restart the worker before the next test run. |
| `SESSION_MISMATCH` or `TRANSACTION_RECOVERY_FAILED` on a business route | The session guard rejected the request before route execution | Fatal for the suite. Subsequent tests in the class fail fast with the original error. |

## 📄 Copyright

© 2026 Grand Media LLC. All rights reserved.

GMX Framework and its logo are trademarks of Grand Media LLC.