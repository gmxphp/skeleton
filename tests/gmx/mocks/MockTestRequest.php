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

namespace tests\gmx\mocks;

use gmx\net\Request;

/**
 * Class MockTestRequest
 *
 * This class extends the base Request class to provide a controllable environment
 * for testing HTTP requests in the GMX framework. It allows for easy manipulation
 * of request parameters and server variables without affecting the global state.
 *
 * @package tests\gmx\mocks
 * @extends Request
 */
class MockTestRequest extends Request
{
    /**
     * @var array Default server variables
     */
    private array $defaultServerVars = [
        'HTTPS' => 'off',
        'REQUEST_METHOD' => 'GET',
        'HTTP_HOST' => 'localhost',
        'REMOTE_ADDR' => '127.0.0.1',
        'REQUEST_URI' => '/',
        'SCRIPT_NAME' => '/index.php',
        'HTTP_CONTENT_TYPE' => 'application/json; charset=utf-8',
        'HTTP_USER_AGENT' => 'TestUserAgent',
    ];

    /**
     * @var array Simulated server variables for testing
     */
    private array $serverVars = [];

    /**
     * TestRequest constructor.
     *
     * Initializes a new TestRequest instance with custom configuration.
     * This constructor sets up the simulated server environment and
     * prepares the request object for testing purposes.
     *
     * @param array $config Configuration array to initialize the request
     */
    public function __construct(array $config = [])
    {
        $this->initialize($config);
    }

    /**
     * Initializes a TestRequest instance with custom configuration.
     *
     * @param array $config Configuration array to initialize the request
     */
    public function initialize(array $config): void
    {
        $this->reset();
        $fullConfig = $this->configure($config);
        $this->init($fullConfig);
    }

    /**
     * Configure the TestRequest with custom settings.
     *
     * @param array $config Configuration array to update the request
     */
    private function configure(array $config): array
    {
        if (isset($config['method'])) {
            $this->serverVars['REQUEST_METHOD'] = $config['method'];
        }
        if (isset($config['type'])) {
            $this->serverVars['CONTENT_TYPE'] = $config['type'];
        }
        if (isset($config['url'])) {
            $this->serverVars['REQUEST_URI'] = $config['url'];
        }
        if (isset($config['host'])) {
            $this->serverVars['HTTP_HOST'] = $config['host'];
        }
        if (isset($config['ip'])) {
            $this->serverVars['REMOTE_ADDR'] = $config['ip'];
        }
        if (isset($config['user_agent'])) {
            $this->serverVars['HTTP_USER_AGENT'] = $config['user_agent'];
        }
        if (isset($config['origin'])) {
            $this->serverVars['HTTP_ORIGIN'] = $config['origin'];
        }
        if (isset($config['scheme']) && $config['scheme'] === 'https') {
            $this->serverVars['HTTPS'] = 'on';
        }

        return [
            'cookies'    => $config['cookies'] ?? [],
            'data'       => $config['data'] ?? [],
            'files'      => $config['files'] ?? [],
            'query'      => $config['query'] ?? [],
            'secure'     => $this->getScheme() === 'https',
            'length'     => intval($this->getVar('CONTENT_LENGTH', 0)),
            'accept'     => $this->getVar('HTTP_ACCEPT'),
            'base'       => str_replace(['\\', ' '], ['/', '%20'], dirname($this->getVar('SCRIPT_NAME'))),
            'host'       => $this->getVar('HTTP_HOST'),
            'ip'         => $this->getVar('HTTP_X_REQUEST_IP', $this->getVar('REMOTE_ADDR')),
            'method'     => $this->getMethod(),
            'origin'     => $this->getVar('HTTP_ORIGIN'),
            'proxy_ip'   => $config['proxy_ip'] ?? '',
            'referrer'   => $this->getVar('HTTP_REFERER'),
            'scheme'     => $this->getScheme(),
            'type'       => $this->getVar('CONTENT_TYPE'),
            'url'        => str_replace('@', '%40', $this->getVar('REQUEST_URI', '/')),
            'user_agent' => $this->getVar('HTTP_USER_AGENT'),
        ];
    }

    /**
     * Reset the TestRequest to its default state.
     */
    public function reset(): self
    {
        $this->serverVars = $this->defaultServerVars;
        return $this;
    }

    /**
     * Get a server variable value.
     *
     * This method overrides the parent getVar method to use the simulated
     * server variables instead of the actual $_SERVER global.
     *
     * @param string $var The name of the server variable
     * @param string $default The default value if the variable is not set
     */
    public function getVar(string $var, $default = '')
    {
        return $this->serverVars[$var] ?? $default;
    }

    /**
     * Set a custom header for the request.
     *
     * This method allows setting custom headers for testing purposes.
     *
     * @param string $name The name of the header
     * @param string $value The value of the header
     */
    public function setHeader(string $name, string $value): void
    {
        $this->serverVars['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
    }

    /**
     * Get the scheme (http/https) of the request.
     *
     * This method overrides the parent getScheme method to use the simulated
     * server variables for determining the scheme.
     */
    public function getScheme(): string
    {
        return isset($this->serverVars['HTTPS']) && $this->serverVars['HTTPS'] === 'on' ? 'https' : 'http';
    }

    /**
     * Get the HTTP method of the request.
     *
     * This method overrides the parent getMethod method to use the simulated
     * server variables for determining the HTTP method.
     */
    public function getMethod(): string
    {
        return $this->serverVars['REQUEST_METHOD'] ?? 'GET';
    }
}
