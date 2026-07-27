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

use tests\gmx\e2e\E2eHttpTransport;
use tests\gmx\e2e\TestKitClient;
use tests\gmx\e2e\WriteProxyTestDatabase;
use tests\gmx\mocks\MockTestRequest;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Class AbstractIntegrationTestCase
 *
 * Foundation for integration tests. The ONLY class with a mode-dependent
 * lifecycle:
 *
 *   mock (default) — in-process route execution against mocked Request/Response,
 *                    local DB transaction isolation (behavior unchanged).
 *
 *   e2e            — real HTTP against the worker via the testKit
 *                    control protocol:
 *                      setUpBeforeClass    → POST /_test/session/begin
 *                      setUp               → POST /_test/tx/begin
 *                      mockHttpTransaction → real HTTP + X-GMX-Test-Session
 *                      tearDown            → POST /_test/tx/rollback (finally)
 *                      tearDownAfterClass  → POST /_test/session/end (finally)
 *                    The local PHPUnit DB connection becomes a read-only
 *                    control connection (READ UNCOMMITTED + server read-only).
 *
 * The public test contract (mockHttpTransaction / HttpTransactionBuilder /
 * capturedStatus / capturedDataParsedJson / fixtures / assertException)
 * is identical in both modes.
 *
 * @abstract
 * @package tests\gmx
 * @extends AbstractBaseTestCase
 */
abstract class AbstractIntegrationTestCase extends AbstractBaseTestCase
{
    protected MockTestRequest $testRequest;
    protected mixed $testResponse;

    protected static ?TestKitClient $testKitClient = null;
    protected ?E2eHttpTransport $e2eTransport = null;
    private bool $e2eTestStarted = false;

    /**
     * Mocks an HTTP transaction including request and response.
     *
     * In e2e mode the transaction is executed as a real HTTP request against
     * the worker; the builder contract (capturedStatus/capturedData) is intact.
     *
     * @param HttpTransactionBuilder $builder The transaction builder object
     * @throws InvalidArgumentException If the builder contains invalid data
     */
    public function mockHttpTransaction(HttpTransactionBuilder $builder): void
    {
        if (self::isE2eMode()) {
            if ($this->e2eTransport === null) {
                throw new RuntimeException('E2e transport is not initialized: setUp() was not executed.');
            }
            $this->e2eTransport->execute($builder);
            return;
        }

        $this->configureMockRequest($builder->path, $builder->method, $builder->requestBody, $builder->options, $builder->headers);
        $this->configureMockResponse($builder->capturedStatus, $builder->capturedData);
        $this->app->executeRoute();

        // Simulate full HTTP lifecycle that normally happens in app->run()
        $this->app->events()->dispatch('gmx.response.before_send');
    }

    /**
     * Configure the mock Request object.
     *
     * @param string $path The request path
     * @param string $method The HTTP method (default: 'GET')
     * @param array $requestBody The request body for POST, PUT, PATCH requests
     * @param array $options Additional options for the request
     * @param array $headers Custom headers for the request
     * @throws InvalidArgumentException If invalid options are provided
     */
    protected function configureMockRequest(
        string $path,
        string $method = 'GET',
        array $requestBody = [],
        array $options = [],
        array $headers = []
    ): void {
        [$path, $queryParams] = $this->extractQueryParams($path);

        $defaultOptions = $this->getDefaultOptions($path, $method, $queryParams, $requestBody);

        $config = $this->validateAndMergeOptions($defaultOptions, $options);

        $this->testRequest->initialize($config);

        foreach ($headers as $name => $value) {
            $this->testRequest->setHeader($name, $value);
        }
    }

    /**
     * Configure the mock Response object.
     *
     * Sets up callback methods.
     * @param int|null $capturedStatus Reference to store the captured status
     * @param mixed $capturedData Reference to store the captured data
     */
    protected function configureMockResponse(?int &$capturedStatus, mixed &$capturedData): void
    {
        $bodyContent = '';

        $this->testResponse->method('setStatus')
            ->willReturnCallback(function ($status) use (&$capturedStatus) {
                $capturedStatus = $status;
                return $this->testResponse;
            });

        $this->testResponse->method('getStatus')
            ->willReturnCallback(function () use (&$capturedStatus) {
                return $capturedStatus;
            });

        $this->testResponse->method('write')
            ->willReturnCallback(function ($data) use (&$capturedData, &$bodyContent) {
                $capturedData = $data;
                $bodyContent = $data;
                return $this->testResponse;
            });

        $this->testResponse->method('json')
            ->willReturnCallback(function ($data) use (&$capturedData, &$bodyContent) {
                $jsonData = json_encode($data);
                $capturedData = $jsonData;
                $bodyContent = $jsonData;
                return $this->testResponse;
            });

        $this->testResponse->method('getBody')
            ->willReturnCallback(function () use (&$bodyContent) {
                return $bodyContent;
            });

        $this->testResponse->method('clearBody')
            ->willReturnCallback(function () use (&$bodyContent) {
                $bodyContent = '';
                return $this->testResponse;
            });
    }

    /**
     * Extracts query parameters from a given path.
     *
     * This method parses the provided path, separating the actual path from any query parameters.
     * If query parameters are present, they are extracted and returned as an associative array.
     *
     * @param string $path The full path, potentially including query parameters
     * @return array An array containing two elements:
     *               - The path without query parameters (string)
     *               - An associative array of extracted query parameters (array)
     */
    private function extractQueryParams(string $path): array
    {
        $queryParams = [];
        $parsedUrl = parse_url($path);
        if (isset($parsedUrl['query'])) {
            parse_str($parsedUrl['query'], $queryParams);
            // Remove query from the path for setting updated URL
            $path = $parsedUrl['path'];
        }
        return [$path, $queryParams];
    }

    /**
     * Generates default options for an HTTP request.
     *
     * This method creates a standard set of options for an HTTP request, including default values
     * for various HTTP headers and request properties. It incorporates the provided path, method,
     * query parameters, and request body into the default options.
     *
     * @param string $path The request path
     * @param string $method The HTTP method (e.g., GET, POST, PUT)
     * @param array $queryParams An associative array of query parameters
     * @param array $requestBody The request body data (for POST, PUT, PATCH requests)
     * @return array An associative array of default request options
     */
    private function getDefaultOptions(string $path, string $method, array $queryParams, array $requestBody): array
    {
        return [
            'url' => $path,
            'method' => $method,
            'data' => $requestBody,
            'query' => $queryParams,
            'cookies' => [],
            'files' => [],
            'scheme' => 'http',
            'host' => 'localhost',
            'ip' => '127.0.0.1',
            'secure' => false,
            'accept' => '',
            'origin' => '',
            'proxy_ip' => '',
            'referrer' => '',
            'type' => 'application/json; charset=utf-8',
            'user_agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/128.0.0.0 Safari/537.36',
        ];
    }

    /**
     * Validates and merges custom options with default options.
     *
     * This method checks the provided custom options against a set of allowed keys (defined by the default options).
     * It then merges the custom options with the default options, with custom options taking precedence.
     *
     * @param array $defaultOptions The default set of options
     * @param array $options Custom options to be merged and validated
     * @return array The merged and validated options
     * @throws InvalidArgumentException If an unsupported option key is provided
     */
    private function validateAndMergeOptions(array $defaultOptions, array $options): array
    {
        // Validate keys in options against the defaults
        foreach (array_keys($options) as $key) {
            if (!array_key_exists($key, $defaultOptions)) {
                throw new InvalidArgumentException("Unsupported option key: '$key'.");
            }
        }

        // Override defaults with any options passed in
        return array_merge($defaultOptions, $options);
    }

    /**
     * Sets up the mock request object for testing.
     */
    private function setUpRequest(): void
    {
        $this->testRequest = new MockTestRequest();
        $this->mockMethod('request', $this->testRequest);
    }

    /**
     * Sets up the mock response object for testing.
     */
    private function setUpResponse(): void
    {
        $this->testResponse = $this->getMockBuilder(get_class($this->app->response()))
            ->disableOriginalConstructor()
            ->onlyMethods(['setStatus', 'getStatus', 'write', 'json', 'getBody', 'clearBody'])
            ->getMock();

        $this->mockMethod('response', $this->testResponse);
    }

    /**
     * Set up the test suite.
     *
     * mock: local schema + fixtures + outer transaction (parent behavior).
     * e2e : session/begin on the worker; fixtures/references come from the
     *       response; the local connection is a read-only control connection.
     */
    public static function setUpBeforeClass(): void
    {
        if (!self::isE2eMode()) {
            parent::setUpBeforeClass();
            return;
        }

        self::detectCurrentModule();

        if (self::$databaseInitialized) {
            return;
        }

        $testing = self::getTestingConfig();
        self::$testKitClient = new TestKitClient(
            $testing['base_url'],
            $testing['secret'],
            $testing['http_timeout']
        );

        $sessionStarted = false;
        try {
            $session = self::$testKitClient->beginSession(self::detectCurrentModule());
            $sessionStarted = true;

            self::$fixtureReferences = $session['references'];
            self::$fixtureData = $session['fixture_data'];

            $config = self::parseConfigFile(static::getConfigFile());
            self::$db = new WriteProxyTestDatabase($config['db'], self::$testKitClient);
            self::$db->use(self::$db->resolveDatabaseName(static::DEFAULT_DATABASE_ALIAS));

            self::$databaseInitialized = true;
        } catch (Throwable $e) {
            // Best-effort immediate cleanup: session/end is idempotent on the worker.
            if ($sessionStarted) {
                try {
                    self::$testKitClient->endSession();
                } catch (Throwable) {
                    // The original initialization error takes precedence.
                }
            }
            self::$testKitClient = null;

            throw new RuntimeException(
                'Failed to initialize e2e test environment: ' . $e->getMessage(),
                0,
                $e
            );
        }
    }

    /**
     * Clean up the test suite.
     *
     * e2e: session/end is executed even if individual tests or tx/rollback
     * failed — the worker call is idempotent.
     */
    public static function tearDownAfterClass(): void
    {
        if (!self::isE2eMode()) {
            parent::tearDownAfterClass();
            return;
        }

        try {
            self::$testKitClient->endSession();
        } finally {
            self::$testKitClient = null;
            // Parent cleanup is safe: ReadOnlyTestDatabase transaction
            // methods are no-ops and self::$db access is null-safe.
            parent::tearDownAfterClass();
        }
    }

    /**
     * Set up the test case.
     *
     * The local Engine is booted in both modes: tests rely on app() helpers
     * (idEncode etc.) even when routing goes over real HTTP. In e2e the local
     * beginTransaction() inside parent::setUp() is a no-op on the read-only
     * control connection; real isolation is opened via /_test/tx/begin.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRequest();
        $this->setUpResponse();

        if (self::isE2eMode()) {
            if (self::$testKitClient === null) {
                throw new RuntimeException('TestKitClient is not initialized: setUpBeforeClass() failed?');
            }

            self::$testKitClient->beginTest();
            $this->e2eTestStarted = true;

            $this->e2eTransport = new E2eHttpTransport(
                self::$testKitClient,
                self::getTestingConfig()['base_url'],
                self::getTestingConfig()['http_timeout']
            );
        }
    }

    /**
     * Clean up after each test.
     *
     * e2e: tx/rollback is executed in finally-semantics only if tx/begin
     * succeeded; local teardown always runs afterwards.
     */
    protected function tearDown(): void
    {
        if (!self::isE2eMode()) {
            parent::tearDown();
            return;
        }

        try {
            if ($this->e2eTestStarted) {
                self::$testKitClient->rollbackTest();
            }
        } finally {
            $this->e2eTestStarted = false;
            $this->e2eTransport = null;
            parent::tearDown();
        }
    }
}
