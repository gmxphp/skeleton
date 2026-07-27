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

use RuntimeException;

/**
 * Carrier exception for an exception that occurred inside the worker.
 *
 * The original throwable is NOT reconstructed. AbstractBaseTestCase::assertException()
 * matches the expected class against getOriginalClass() via is_a(..., true) —
 * the class hierarchy is available locally because the codebase is shared.
 *
 * If not intercepted by assertException(), the test fails with a readable
 * message containing the original FQCN and message.
 */
final class RemoteTestException extends RuntimeException
{
    public function __construct(
        private readonly string $originalClass,
        private readonly string $originalMessage,
        private readonly int $originalCode
    ) {
        parent::__construct(
            sprintf(
                'Remote exception %s: %s',
                $originalClass,
                $originalMessage
            ),
            $originalCode
        );
    }

    public function getOriginalClass(): string
    {
        return $this->originalClass;
    }

    public function getOriginalMessage(): string
    {
        return $this->originalMessage;
    }

    public function getOriginalCode(): int
    {
        return $this->originalCode;
    }
}
