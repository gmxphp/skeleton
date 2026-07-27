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
use Throwable;

final class TestKitProtocolException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly ?string $errorCode = null,
        private readonly ?int $httpStatus = null,
        ?Throwable $previous = null
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }

    public function getHttpStatus(): ?int
    {
        return $this->httpStatus;
    }
}
