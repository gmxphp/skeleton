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

use tests\gmx\HttpTransactionBuilder;
use CURLFile;
use InvalidArgumentException;

/**
 * Executes an HttpTransactionBuilder as a real HTTP request against
 * the worker. The builder contract stays intact:
 * capturedStatus / capturedData / capturedDataParsedJson() work exactly
 * as in mock mode.
 *
 * A 4xx/5xx business response is NOT an exception — EXCEPT when the worker
 * session guard rejects the request with a testKit infrastructure code
 * (SESSION_MISMATCH after a worker restart, or TRANSACTION_RECOVERY_FAILED
 * when the protected transaction was destroyed). Such responses are fatal
 * for the whole suite and must never degrade into an ordinary assertion
 * failure on capturedStatus.
 */
class E2eHttpTransport
{
    /** Mirrors the allowed option keys of the mock transport for strict parity. */
    private const ALLOWED_OPTION_KEYS = [
        'url',
        'method',
        'data',
        'query',
        'cookies',
        'files',
        'scheme',
        'host',
        'ip',
        'secure',
        'accept',
        'origin',
        'proxy_ip',
        'referrer',
        'type',
        'user_agent',
    ];

    public function __construct(
        private readonly TestKitClient $client,
        private readonly string $baseUrl,
        private readonly int $timeout
    ) {}

    public function execute(HttpTransactionBuilder $builder): void
    {
        $options = $this->validateOptions($builder->options);

        $url = $this->baseUrl . $builder->path;
        $method = strtoupper($builder->method);

        [$bodyPayload, $contentType] = $this->buildBody($method, $builder->requestBody, $options);

        $headers = $this->buildHeaders($builder->headers, $options, $contentType);

        $curlOptions = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => $this->timeout,
            CURLOPT_HTTPHEADER => $headers,
        ];

        if ($method === 'HEAD') {
            $curlOptions[CURLOPT_NOBODY] = true;
        }

        if ($bodyPayload !== null) {
            $curlOptions[CURLOPT_POSTFIELDS] = $bodyPayload;
        }

        $responseHeaders = [];
        $curlOptions[CURLOPT_HEADERFUNCTION] = static function ($ch, string $line) use (&$responseHeaders): int {
            $length = strlen($line);
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            return $length;
        };

        $ch = curl_init($url);
        curl_setopt_array($ch, $curlOptions);

        $responseBody = curl_exec($ch);
        $curlError = curl_error($ch);
        $httpStatus = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        if ($responseBody === false) {
            throw new TestKitProtocolException(
                "E2e HTTP request '$method {$builder->path}' failed: $curlError " .
                    "(url: $url, timeout: {$this->timeout}s)."
            );
        }

        // Fill the builder BEFORE any exception handling: assertions on
        // capturedStatus / capturedDataParsedJson() must work either way.
        $builder->capturedStatus = $httpStatus;
        $builder->capturedData = (string) $responseBody;

        $exceptionClass = $responseHeaders['x-gmx-test-exception'] ?? null;

        // Session-guard rejections carry no exception headers: the guard fires
        // before route execution. Detect them here and fail the suite fast.
        if ($exceptionClass === null) {
            $this->assertNotInfrastructureRejection($method, $builder->path, $httpStatus, (string) $responseBody);
            return;
        }

        $encodedMessage = $responseHeaders['x-gmx-test-exception-message'] ?? '';
        $message = base64_decode($encodedMessage, true);
        if ($message === false) {
            throw new TestKitProtocolException(
                "Invalid base64 in X-GMX-Test-Exception-Message header (exception class: $exceptionClass)."
            );
        }

        throw new RemoteTestException(
            $exceptionClass,
            $message,
            (int) ($responseHeaders['x-gmx-test-exception-code'] ?? '0')
        );
    }

    /**
     * Detects a testKit infrastructure rejection of a business request.
     *
     * Ordinary business 4xx/5xx responses pass through untouched (parity with
     * tests asserting response codes directly). Only the standard error
     * envelope with a code from TestKitClient::FATAL_ERROR_CODES is treated
     * as fatal.
     */
    private function assertNotInfrastructureRejection(
        string $method,
        string $path,
        int $httpStatus,
        string $responseBody
    ): void {
        if ($httpStatus < 400) {
            return;
        }

        $envelope = json_decode($responseBody, true);
        if (!is_array($envelope) || ($envelope['status'] ?? null) !== 'error') {
            return;
        }

        $errorCode = (string) ($envelope['error']['code'] ?? '');
        if (!in_array($errorCode, TestKitClient::FATAL_ERROR_CODES, true)) {
            return;
        }

        $errorMessage = (string) ($envelope['error']['message'] ?? '');

        $suffix = $errorCode === 'SESSION_MISMATCH'
            ? ' (worker was restarted? The suite state is no longer valid and must fail.)'
            : ' (worker transaction stack is compromised; restart the worker.)';

        $reason = "Business request '$method $path' was rejected by the worker session guard " .
            "[$errorCode]: $errorMessage$suffix";

        $this->client->markFatal($reason);

        throw new TestKitProtocolException($reason, $errorCode, $httpStatus);
    }

    private function validateOptions(array $options): array
    {
        foreach (array_keys($options) as $key) {
            if (!in_array($key, self::ALLOWED_OPTION_KEYS, true)) {
                throw new InvalidArgumentException("Unsupported option key: '$key'.");
            }
        }
        return $options;
    }

    /**
     * @return array{0: string|array|null, 1: string|null} [payload, contentType]
     *         Multipart payloads return contentType=null (curl sets the boundary itself).
     */
    private function buildBody(string $method, array $requestBody, array $options): array
    {
        $hasFiles = !empty($options['files']);

        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true) && empty($requestBody) && !$hasFiles) {
            return [null, null];
        }

        $type = strtolower((string) ($options['type'] ?? 'application/json; charset=utf-8'));

        if ($hasFiles || str_contains($type, 'multipart/form-data')) {
            $fields = $this->flattenFields($requestBody);
            foreach (($options['files'] ?? []) as $field => $file) {
                $fields[$field] = $this->toCurlFile($field, $file);
            }
            return [$fields, null];
        }

        if (str_contains($type, 'application/x-www-form-urlencoded')) {
            return [http_build_query($requestBody), (string) $options['type']];
        }

        $encoded = json_encode($requestBody);
        if ($encoded === false) {
            throw new TestKitProtocolException('Unable to JSON-encode the request body: ' . json_last_error_msg());
        }

        return [$encoded, (string) ($options['type'] ?? 'application/json; charset=utf-8')];
    }

    /**
     * @return list<string>
     */
    private function buildHeaders(array $builderHeaders, array $options, ?string $contentType): array
    {
        $headers = [
            'X-GMX-Test-Session' => $this->client->getSessionId(),
        ];

        if (isset($options['ip'])) {
            $headers['X-Request-IP'] = (string) $options['ip'];
        }
        if (isset($options['proxy_ip']) && $options['proxy_ip'] !== '') {
            $headers['X-Forwarded-For'] = (string) $options['proxy_ip'];
        }
        if (isset($options['host'])) {
            $headers['Host'] = (string) $options['host'];
        }
        if (isset($options['user_agent'])) {
            $headers['User-Agent'] = (string) $options['user_agent'];
        }
        if (isset($options['accept']) && $options['accept'] !== '') {
            $headers['Accept'] = (string) $options['accept'];
        }
        if (isset($options['origin']) && $options['origin'] !== '') {
            $headers['Origin'] = (string) $options['origin'];
        }
        if (isset($options['referrer']) && $options['referrer'] !== '') {
            $headers['Referer'] = (string) $options['referrer'];
        }
        if (!empty($options['cookies']) && is_array($options['cookies'])) {
            $pairs = [];
            foreach ($options['cookies'] as $name => $value) {
                $pairs[] = $name . '=' . $value;
            }
            $headers['Cookie'] = implode('; ', $pairs);
        }

        if ($contentType !== null) {
            $headers['Content-Type'] = $contentType;
        }

        // Explicit test headers take precedence over option-derived ones.
        foreach ($builderHeaders as $name => $value) {
            $headers[$name] = $value;
        }

        $lines = ['Expect:'];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        return $lines;
    }

    /**
     * Flattens nested arrays into bracket notation for multipart payloads
     * (curl rejects nested arrays in CURLOPT_POSTFIELDS).
     */
    private function flattenFields(array $data, string $prefix = ''): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            $name = $prefix === '' ? (string) $key : $prefix . '[' . $key . ']';
            if (is_array($value)) {
                $result += $this->flattenFields($value, $name);
            } else {
                $result[$name] = (string) $value;
            }
        }
        return $result;
    }

    private function toCurlFile(string $field, mixed $file): CURLFile
    {
        if (is_string($file)) {
            return new CURLFile($file, '', basename($file));
        }

        if (is_array($file) && isset($file['tmp_name'])) {
            return new CURLFile(
                (string) $file['tmp_name'],
                (string) ($file['type'] ?? ''),
                (string) ($file['name'] ?? basename((string) $file['tmp_name']))
            );
        }

        throw new InvalidArgumentException(
            "Unsupported file definition for field '$field': expected a path string or a \$_FILES-like array."
        );
    }
}
