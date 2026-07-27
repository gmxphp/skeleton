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

use InvalidArgumentException;

/**
 * Class HttpTransactionBuilder
 *
 * A builder class for creating mock HTTP transactions in GMX framework tests.
 * This class provides a fluent interface to construct HTTP request and response
 * configurations for use in integration tests.
 *
 * @package tests\gmx
 */
class HttpTransactionBuilder
{
    public string $path = '';
    public string $basePath = '';
    public string $method = 'GET';
    public array $headers = [];
    public array $requestBody = [];
    public array $queryParams = [];
    public array $options = [];
    public ?int $capturedStatus = null;
    public ?string $capturedData = null;

    /**
     * Creates a new instance of the HttpTransactionBuilder.
     */
    public static function create(): self
    {
        return new self();
    }

    /**
     * Sets the request path.
     *
     * @param string $path The request path
     *
     * @throws InvalidArgumentException If the path is empty
     */
    public function setPath(string $path): self
    {
        if (empty($path)) {
            throw new InvalidArgumentException('Path cannot be empty');
        }

        $parts = explode('?', $path, 2);
        $this->basePath = $parts[0];
        $this->path = $path;

        if (isset($parts[1])) {
            parse_str($parts[1], $existingParams);
            $this->queryParams = array_merge($this->queryParams, $existingParams);
        }

        return $this;
    }

    /**
     * Adds a single query parameter.
     * Automatically updates the path with the new parameter.
     *
     * @param string $key Parameter name
     * @param mixed $value Parameter value
     */
    public function addQueryParam(string $key, $value): self
    {
        $this->queryParams[$key] = $value;
        $this->updatePath();
        return $this;
    }

    /**
     * Sets query parameters for the request.
     * Automatically updates the path with query parameters.
     *
     * @param array $params Associative array of query parameters
     */
    public function setQueryParams(array $params): self
    {
        $this->queryParams = $params;
        $this->updatePath();
        return $this;
    }

    /**
     * Sets a specific HTTP header.
     *
     * @param string $name The header name
     * @param string $value The header value
     */
    public function setHeader(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    /**
     * Sets multiple HTTP headers.
     *
     * @param array $headers An associative array of headers
     */
    public function setHeaders(array $headers): self
    {
        $this->headers = array_merge($this->headers, $headers);
        return $this;
    }

    /**
     * Sets the HTTP method.
     *
     * @param string $method The HTTP method
     *
     * @throws InvalidArgumentException If the method is invalid
     */
    public function setMethod(string $method): self
    {
        $validMethods = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'TRACE'];
        if (!in_array(strtoupper($method), $validMethods)) {
            throw new InvalidArgumentException('Invalid HTTP method');
        }
        $this->method = strtoupper($method);
        return $this;
    }

    /**
     * Sets the request body data.
     *
     * @param array $requestBody The request body data
     */
    public function setRequestBody(array $requestBody): self
    {
        $this->requestBody = $requestBody;
        return $this;
    }

    /**
     * Sets additional options for the request.
     *
     * @param array $options The additional options
     */
    public function setOptions(array $options): self
    {
        $this->options = $options;
        return $this;
    }

    /**
     * Sets the captured HTTP status code.
     *
     * @param int $status The HTTP status code
     *
     * @throws InvalidArgumentException If the status code is invalid
     */
    public function setCapturedStatus(int $status): self
    {
        if ($status < 100 || $status >= 600) {
            throw new InvalidArgumentException('Invalid HTTP status code');
        }
        $this->capturedStatus = $status;
        return $this;
    }

    /**
     * Sets the captured response data.
     *
     * @param string $data The response data
     */
    public function setCapturedData(string $data): self
    {
        $this->capturedData = $data;
        return $this;
    }

    /**
     * Updates the path property with query parameters.
     */
    private function updatePath(): void
    {
        $basePath = explode('?', $this->path)[0];

        if (!empty($this->queryParams)) {
            $queryString = http_build_query($this->queryParams);
            $this->path = $basePath . '?' . $queryString;
        } else {
            $this->path = $basePath;
        }
    }

    /**
     * Parses the captured data as JSON and returns it as an associative array.
     *
     * @throws InvalidArgumentException If the captured data is not a valid JSON string
     */
    public function capturedDataParsedJson(): array
    {
        if ($this->capturedData === null) {
            return [];
        }

        $data = json_decode($this->capturedData, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new InvalidArgumentException('Captured data is not a valid JSON string: ' . json_last_error_msg());
        }

        return $data;
    }

    /**
     * Builds and returns the mock transaction data.
     *
     * This method compiles all set properties into an array representing
     * the complete HTTP transaction configuration.
     *
     * @throws InvalidArgumentException If required fields are missing
     */
    public function build(): array
    {
        if (empty($this->path)) {
            throw new InvalidArgumentException('Path is required');
        }

        return [
            'path' => $this->path,
            'method' => $this->method,
            'queryParams' => $this->queryParams,
            'requestBody' => $this->requestBody,
            'options' => $this->options,
            'capturedStatus' => $this->capturedStatus,
            'capturedData' => $this->capturedData,
            'headers' => $this->headers,
        ];
    }
}
