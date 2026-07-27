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

namespace tests\gmx\e2e;

/**
 * HTTP client of the testKit control protocol (session/tx/exec lifecycle).
 *
 * Fatal infrastructure errors (SESSION_MISMATCH, TRANSACTION_RECOVERY_FAILED)
 * latch the client: all subsequent control calls fail fast with the original
 * reason instead of producing a cascade of confusing per-test errors.
 * endSession() bypasses the latch — it is the recovery entry point and must
 * always attempt to clean up the worker connection.
 */
class TestKitClient
{
    private const BINARY_MARKER = '__gmx_test_binary__';

    /** Error codes that invalidate the whole suite. */
    public const FATAL_ERROR_CODES = ['SESSION_MISMATCH', 'TRANSACTION_RECOVERY_FAILED'];

    private ?string $sessionId = null;
    private ?string $fatalReason = null;

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $secret,
        private readonly int $timeout
    ) {
        if ($this->secret === '') {
            throw new TestKitProtocolException(
                'GMX_TEST_KIT_SECRET is empty. E2e mode requires a non-empty secret ' .
                    'matching the worker configuration (GMX_TEST_KIT_ENABLED=true).'
            );
        }
    }

    public function getSessionId(): string
    {
        if ($this->sessionId === null) {
            throw new TestKitProtocolException('No active test session: beginSession() was not called.');
        }
        return $this->sessionId;
    }

    /**
     * Marks the suite as fatally broken (worker restart / compromised transaction).
     * Called both internally and by E2eHttpTransport when a business request
     * hits the worker-side session guard.
     */
    public function markFatal(string $reason): void
    {
        $this->fatalReason ??= $reason;
    }

    /**
     * POST /_test/session/begin
     *
     * @return array{session_id: string, references: array, fixture_data: array}
     */
    public function beginSession(string $module): array
    {
        $data = $this->request('/_test/session/begin', ['module' => $module], false);

        if (!isset($data['session_id']) || !is_string($data['session_id'])) {
            throw new TestKitProtocolException('session/begin response does not contain a session_id.');
        }

        $this->sessionId = $data['session_id'];

        return [
            'session_id' => $data['session_id'],
            'references' => $data['references'] ?? [],
            'fixture_data' => $this->decodeBinaryMarkers($data['fixture_data'] ?? []),
        ];
    }

    /**
     * POST /_test/tx/begin — per-test isolation level (savepoint on the worker side).
     */
    public function beginTest(): void
    {
        $this->assertNotFatal('tx/begin');
        $this->request('/_test/tx/begin', null, true);
    }

    /**
     * POST /_test/tx/rollback — rolls back changes of the current test only.
     */
    public function rollbackTest(): void
    {
        $this->assertNotFatal('tx/rollback');
        $this->request('/_test/tx/rollback', null, true);
    }

    /**
     * POST /_test/session/end — idempotent full rollback of the fixture transaction.
     *
     * Recovery entry point: intentionally bypasses the fatal latch. The worker
     * may report a previously registered transaction violation here even after
     * a successful physical cleanup — such an error must fail the suite.
     */
    public function endSession(): void
    {
        try {
            $this->request('/_test/session/end', null, true);
        } finally {
            $this->sessionId = null;
        }
    }

    /**
     * POST /_test/exec — single prepared statement on the worker-owned connection.
     *
     * @param list<mixed> $params Positional parameters (JSON list, not an object)
     * @return array Either {affected_rows, last_insert_id} or {rows}
     */
    public function exec(string $statement, array $params = []): array
    {
        $this->assertNotFatal('exec');

        if (array_is_list($params) === false) {
            throw new TestKitProtocolException('/_test/exec accepts only positional (list) params.');
        }

        return $this->request('/_test/exec', ['statement' => $statement, 'params' => $params], true);
    }

    private function assertNotFatal(string $operation): void
    {
        if ($this->fatalReason !== null) {
            throw new TestKitProtocolException(
                "testKit '$operation' skipped: the suite is fatally broken. Original reason: {$this->fatalReason}"
            );
        }
    }

    private function request(string $endpoint, ?array $body, bool $withSession): array
    {
        $url = $this->baseUrl . $endpoint;

        $headers = [
            'X-GMX-Test-Secret: ' . $this->secret,
            'Expect:',
        ];
        if ($withSession && $this->sessionId !== null) {
            $headers[] = 'X-GMX-Test-Session: ' . $this->sessionId;
        }

        $curlOptions = [
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => $this->timeout,
        ];

        if ($body !== null) {
            $encoded = json_encode($body);
            if ($encoded === false) {
                throw new TestKitProtocolException("Unable to encode request body for $endpoint.");
            }
            $curlOptions[CURLOPT_POSTFIELDS] = $encoded;
            $headers[] = 'Content-Type: application/json';
        }

        $curlOptions[CURLOPT_HTTPHEADER] = $headers;

        $ch = curl_init($url);
        curl_setopt_array($ch, $curlOptions);

        $responseBody = curl_exec($ch);
        $curlError = curl_error($ch);
        $httpStatus = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        if ($responseBody === false) {
            throw new TestKitProtocolException(
                "testKit control request to '$endpoint' failed: $curlError " .
                    "(base_url: {$this->baseUrl}, timeout: {$this->timeout}s). Is the worker running?"
            );
        }

        $envelope = json_decode((string) $responseBody, true);
        if (!is_array($envelope) || !isset($envelope['status'])) {
            throw new TestKitProtocolException(
                "testKit response from '$endpoint' is not a valid envelope (HTTP $httpStatus): " .
                    substr((string) $responseBody, 0, 500),
                '',
                $httpStatus
            );
        }

        if ($envelope['status'] === 'success') {
            return is_array($envelope['data'] ?? null) ? $envelope['data'] : [];
        }

        $errorCode = (string) ($envelope['error']['code'] ?? 'UNKNOWN_ERROR');
        $errorMessage = (string) ($envelope['error']['message'] ?? 'Unknown testKit error');

        $suffix = match ($errorCode) {
            'SESSION_MISMATCH' => ' (worker was restarted? The suite state is no longer valid and must fail.)',
            'TRANSACTION_RECOVERY_FAILED' => ' (worker transaction stack is compromised; restart the worker.)',
            'INVALID_TEST_SECRET' => ' (GMX_TEST_KIT_SECRET does not match the worker configuration.)',
            'NOT_FOUND' => ' (is the testKit module enabled via GMX_TEST_KIT_ENABLED=true?)',
            default => '',
        };

        $exception = new TestKitProtocolException(
            "testKit '$endpoint' failed [$errorCode]: $errorMessage$suffix",
            $errorCode,
            $httpStatus
        );

        if (in_array($errorCode, self::FATAL_ERROR_CODES, true)) {
            $this->markFatal($exception->getMessage());
        }

        throw $exception;
    }

    /**
     * Recursively replaces {"__gmx_test_binary__": "<base64>"} markers with raw bytes.
     * Only an array with a single BINARY_MARKER key is treated as a marker.
     */
    private function decodeBinaryMarkers(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if (
            count($value) === 1
            && array_key_exists(self::BINARY_MARKER, $value)
            && is_string($value[self::BINARY_MARKER])
        ) {
            $decoded = base64_decode($value[self::BINARY_MARKER], true);
            if ($decoded === false) {
                throw new TestKitProtocolException('Invalid base64 in binary fixture marker.');
            }
            return $decoded;
        }

        foreach ($value as $key => $item) {
            $value[$key] = $this->decodeBinaryMarkers($item);
        }

        return $value;
    }
}
