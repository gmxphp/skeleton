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

define('ROOT_PATH', dirname(__DIR__, 2));

require_once ROOT_PATH . '/bootstrap.php';

use gmx\worker\WorkerRunner;
use gmx\X;

X::set([
    'gmx.worker' => true,
]);

X::loadApps();

new WorkerRunner(X::app())->run();
