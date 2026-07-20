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

namespace lib\bootstrap;

use gmx\Engine;

final class EngineCustomizer
{
    public static function apply(Engine $engine): void
    {
        // $engine->register('something', fn () => new Something(...));
    }

    public static function register(): void
    {
        self::apply(app());
    }
}
