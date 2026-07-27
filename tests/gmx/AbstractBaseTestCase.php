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

namespace tests\gmx;

use gmx\cache\RedisManager;
use gmx\db\DatabaseManager;
use gmx\Engine;
use gmx\X;
use tests\gmx\dataset\FixtureLoader;
use tests\gmx\dataset\SqlStatementParser;
use tests\gmx\e2e\RemoteTestException;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use Exception;

/**
 * Class AbstractBaseTestCase
 *
 * This abstract class serves as the foundation for all test cases in the GMX framework.
 * It provides essential setup and teardown functionality for the test environment,
 * including database management and GMX Engine initialization.
 *
 * Key features:
 * - Initializes the GMX Engine for testing
 * - Manages database connections and transactions for test isolation
 * - Provides utility methods for test data setup and configuration loading
 * - Ensures proper cleanup after test execution
 *
 * NOTE: the database lifecycle of unit tests is identical in both testing
 * modes (mock/e2e). Mode-dependent behavior lives exclusively in
 * AbstractIntegrationTestCase.
 *
 * @abstract
 * @package tests\gmx
 * @extends TestCase
 */
abstract class AbstractBaseTestCase extends TestCase
{
    protected const DEFAULT_CONFIG_FILE = 'tests.yml';
    protected const DEFAULT_DATABASE_ALIAS = 'main';
    protected const DEFAULT_APPS_DIR = 'apps';

    protected const TESTING_MODE_MOCK = 'mock';
    protected const TESTING_MODE_E2E = 'e2e';

    protected ?Engine $app = null;

    protected static ?DatabaseManager $db;
    protected static ?RedisManager $redis = null;
    protected static bool $databaseInitialized = false;
    protected static ?string $currentModuleName = null;
    protected static array $fixtureReferences = [];
    protected static array $fixtureData = [];

    private const CONFIG_DIR = '/config/';
    private static ?string $modulePath = null;
    private static ?array $testingConfig = null;

    private static int $testsExecuted = 0;

    /**
     * Get full path of the configuration file.
     */
    protected static function getConfigFile(): string
    {
        $configPath = ROOT_PATH . self::CONFIG_DIR . static::DEFAULT_CONFIG_FILE;
        if (!file_exists($configPath)) {
            throw new RuntimeException("Configuration file not found: $configPath");
        }

        return $configPath;
    }

    /**
     * Returns the resolved `testing` section of the test configuration.
     *
     * The static config is parsed via yaml_parse_file() before the Engine
     * exists, so @env(...) placeholders are resolved here manually.
     *
     * @return array{mode: string, base_url: string, secret: string, http_timeout: int}
     */
    protected static function getTestingConfig(): array
    {
        if (self::$testingConfig === null) {
            $config = self::parseConfigFile(static::getConfigFile());
            $testing = is_array($config['testing'] ?? null) ? $config['testing'] : [];

            $mode = self::resolveEnvValue($testing['mode'] ?? self::TESTING_MODE_MOCK);

            if (!in_array($mode, [self::TESTING_MODE_MOCK, self::TESTING_MODE_E2E], true)) {
                throw new RuntimeException(
                    "Invalid testing.mode '$mode'. Allowed values: 'mock', 'e2e'."
                );
            }

            self::$testingConfig = [
                'mode' => $mode,
                'base_url' => rtrim(
                    self::resolveEnvValue($testing['base_url'] ?? 'http://127.0.0.1:8080/v1'),
                    '/'
                ),
                'secret' => self::resolveEnvValue($testing['secret'] ?? ''),
                'http_timeout' => self::resolveEnvValue($testing['http_timeout'] ?? 30),
            ];
        }

        return self::$testingConfig;
    }

    /**
     * Whether the suite runs in e2e mode (real HTTP against the  worker mode).
     */
    protected static function isE2eMode(): bool
    {
        return self::getTestingConfig()['mode'] === self::TESTING_MODE_E2E;
    }

    /**
     * Resolves the '@env(NAME, "default")' placeholder syntax used in tests.yml.
     */
    private static function resolveEnvValue(mixed $value): mixed
    {
        if (!is_string($value)) {
            return $value;
        }

        if (preg_match('/^@env\(\s*([A-Za-z0-9_]+)\s*(?:,\s*(.+?)\s*)?\)$/', $value, $matches) !== 1) {
            return $value;
        }

        $env = getenv($matches[1]);
        if ($env !== false && $env !== '') {
            return $env;
        }

        return isset($matches[2]) ? trim($matches[2], "'\" ") : '';
    }

    /**
     * Get the path to the current module.
     *
     * @throws RuntimeException If unable to detect the module path
     */
    protected static function getModulePath(): string
    {
        if (self::$modulePath === null) {
            $reflection = new ReflectionClass(static::class);
            $classPath = $reflection->getFileName();
            if (!preg_match('#(.*?/' . static::DEFAULT_APPS_DIR . '/[^/]+)/#', $classPath, $matches)) {
                throw new RuntimeException("Unable to detect module path from: $classPath");
            }
            self::$modulePath = $matches[1];
        }
        return self::$modulePath;
    }

    /**
     * Retrieves fixture reference data for a specific table and key.
     *
     * This method allows access to fixture reference data (typically auto-generated IDs)
     * created during test setup. It can return either a specific reference value or
     * all references for a given table.
     *
     * @param string $tableName The name of the table in the fixture references.
     * @param string|null $key Optional. The unique key identifying the specific reference.
     *                         If null, all references for the table are returned.
     *
     * @return mixed If a key is provided, returns the specific reference value (typically an ID).
     *               If no key is provided, returns an array of all references for the table.
     *               Returns null if no matching reference is found.
     *
     * @throws RuntimeException If the specified table is not found in the fixture references.
     */
    protected static function getFixtureReference(string $tableName, ?string $key = null)
    {
        if (!isset(self::$fixtureReferences[$tableName])) {
            throw new RuntimeException("Fixture references not found for table '$tableName'");
        }

        if ($key !== null) {
            return self::$fixtureReferences[$tableName][$key] ?? null;
        }

        return self::$fixtureReferences[$tableName];
    }

    /**
     * Retrieves fixture data for a specific table and key.
     *
     * This method allows access to fixture data loaded during test setup. It can return
     * either a specific field value or the entire data row for a given table and key.
     *
     * @param string $tableName The name of the table in the fixture data.
     * @param string $key The unique key identifying the specific data row.
     * @param string|null $field Optional. The specific field to retrieve from the data row.
     *                           If null, the entire data row is returned.
     *
     * @return mixed The requested fixture data. If a field is specified, returns the value
     *               of that field. Otherwise, returns the entire data row as an array.
     *
     * @throws RuntimeException If the specified table, key, or field is not found in the fixture data.
     */
    protected static function getFixtureData(string $tableName, string $key, ?string $field = null)
    {
        if (!isset(self::$fixtureData[$tableName][$key])) {
            throw new RuntimeException("Fixture data not found for table '$tableName' with key '$key'");
        }

        $data = self::$fixtureData[$tableName][$key];

        if ($field !== null) {
            if (!isset($data[$field])) {
                throw new RuntimeException(
                    "Field '$field' not found in fixture data for table '$tableName' with key '$key'"
                );
            }
            return $data[$field];
        }

        return $data;
    }

    /**
     * Detect the current module name based on the test file path.
     */
    protected static function detectCurrentModule(): string
    {
        if (self::$currentModuleName === null) {
            self::$currentModuleName = basename(self::getModulePath());
        }
        return self::$currentModuleName;
    }

    /**
     * Mocks a specific method of the application.
     *
     * @param string $method The method to mock
     * @param object $mockObject The mock object to use
     *
     * @throws Exception
     */
    protected function mockMethod(string $method, object $mockObject): void
    {
        $this->app->map($method, function () use ($mockObject) {
            return $mockObject;
        });
    }

    /**
     * Initialize the GMX Engine.
     */
    protected function initializeEngine(): void
    {
        $this->app = new Engine();
        $this->app->path(ROOT_PATH);

        \lib\bootstrap\EngineCustomizer::apply($this->app);

        X::setEngine($this->app);
    }

    /**
     * Load the test configuration.
     */
    protected function loadConfiguration(): void
    {
        $this->app->loadConfig(static::DEFAULT_CONFIG_FILE);
    }

    /**
     * Bootstrap the test environment.
     */
    protected function bootstrapEnvironment(): void
    {
        $this->app->loadApps();
        $this->app->run();

        if (self::$redis === null) {
            self::$redis = $this->app->redis();
        }
    }

    /**
     * Sets up the framework components for testing.
     *
     * This method replaces standard components with mock or test instances
     * specific to the testing environment.
     *
     * @throws Exception
     */
    protected function setUpFrameworkComponents(): void
    {
        $this->mockMethod('db', self::$db);

        if (self::$redis !== null) {
            $this->mockMethod('redis', self::$redis);
        }
    }

    /**
     * Creates the local dataset loader used by mock and unit tests.
     */
    protected static function createFixtureLoader(): FixtureLoader
    {
        if (self::$db === null) {
            throw new RuntimeException('Database is not initialized.');
        }

        return new FixtureLoader(
            self::$db,
            new SqlStatementParser()
        );
    }

    /**
     * Parses a YAML configuration file and returns the configuration data.
     *
     * @param string $filePath The path to the YAML configuration file.
     *
     * @throws Exception If the file does not exist or parsing fails.
     */
    protected static function parseConfigFile(string $filePath): array
    {
        $configData = yaml_parse_file($filePath);

        if ($configData === false) {
            throw new Exception("Failed to parse YAML file: $filePath");
        }

        return $configData;
    }

    /**
     * Asserts that the given callback throws the expected exception.
     *
     * In e2e mode a worker-side exception arrives as RemoteTestException
     * (carrier). In that case the expected class is matched against the
     * original FQCN via is_a(..., true) — inheritance checks keep working
     * because the codebase is shared between PHPUnit and the worker.
     */
    protected function assertException(
        string $expectedException,
        callable $callback,
        string $expectedExceptionMessage = '',
        int $expectedExceptionCode = 0
    ): void {
        $exceptionThrown = false;
        $actualException = null;

        try {
            $callback();
        } catch (\Throwable $e) {
            $exceptionThrown = true;
            $actualException = $e;
        }

        $this->assertTrue(
            $exceptionThrown,
            "Failed asserting that exception of type \"$expectedException\" is thrown."
        );

        if (!$exceptionThrown) {
            return;
        }

        if ($actualException instanceof RemoteTestException) {
            $originalClass = $actualException->getOriginalClass();

            $this->assertTrue(
                is_a($originalClass, $expectedException, true),
                sprintf(
                    'Failed asserting that remote exception "%s" (message: "%s") is an instance of "%s".',
                    $originalClass,
                    $actualException->getOriginalMessage(),
                    $expectedException
                )
            );

            if ($expectedExceptionMessage !== '') {
                $this->assertStringContainsString(
                    $expectedExceptionMessage,
                    $actualException->getOriginalMessage()
                );
            }

            if ($expectedExceptionCode !== 0) {
                $this->assertEquals($expectedExceptionCode, $actualException->getOriginalCode());
            }

            return;
        }

        $this->assertInstanceOf($expectedException, $actualException);

        if ($expectedExceptionMessage !== '') {
            $this->assertStringContainsString($expectedExceptionMessage, $actualException->getMessage());
        }

        if ($expectedExceptionCode !== 0) {
            $this->assertEquals($expectedExceptionCode, $actualException->getCode());
        }
    }

    /**
     * Set up the test environment before running the test suite.
     *
     * IMPORTANT: Order of operations matters!
     * 1. First execute DDL (CREATE TABLE) - MySQL auto-commits these operations
     * 2. Then start transaction and load DML (INSERT fixtures) - these will be isolated per test
     *
     * @throws RuntimeException If initialization fails
     */
    public static function setUpBeforeClass(): void
    {
        self::detectCurrentModule();
        try {
            if (!self::$databaseInitialized) {
                $config = self::parseConfigFile(static::getConfigFile());
                self::$db = new DatabaseManager($config['db'], false);
                self::$db->use(self::$db->resolveDatabaseName(static::DEFAULT_DATABASE_ALIAS));

                $loader = self::createFixtureLoader();
                $loader->applySchema(self::getModulePath());

                self::$db->beginTransaction();

                $dataset = $loader->loadFixtures(self::getModulePath());
                self::$fixtureReferences = $dataset['references'];
                self::$fixtureData = $dataset['fixture_data'];

                self::$databaseInitialized = true;
            }
        } catch (Exception $e) {
            if (self::$db !== null && self::$db->inTransaction()) {
                self::$db->cancelTransaction(true);
            }
            throw new RuntimeException("Failed to initialize test environment: " . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Clean up the test environment after running the test suite.
     */
    public static function tearDownAfterClass(): void
    {
        self::$db->cancelTransaction(true);

        self::$fixtureReferences = [];
        self::$fixtureData = [];
        self::$db = null;
        self::$modulePath = null;
        self::$currentModuleName = null;
        self::$databaseInitialized = false;
    }

    /**
     * Set up the test case.
     *
     * This method is called before each test method.
     * It starts a database transaction to isolate test data.
     */
    protected function setUp(): void
    {
        $this->initializeEngine();
        $this->loadConfiguration();
        $this->setUpFrameworkComponents();
        $this->bootstrapEnvironment();

        self::$db->beginTransaction();
    }

    /**
     * Clean up after the test case.
     *
     * This method is called after each test method.
     * It rolls back the database transaction to remove any changes made during the test.
     */
    protected function tearDown(): void
    {
        try {
            self::$db->cancelTransaction();
        } finally {
            restore_error_handler();
            restore_exception_handler();

            if ($this->app !== null) {
                $this->app->events()->flush();
                $this->app->clear();
                $this->app = null;
            }

            self::$testsExecuted++;

            if ((self::$testsExecuted % 100) === 0) {
                gc_collect_cycles();
            }
        }
    }
}
