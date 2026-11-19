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

date_default_timezone_set('UTC');

require_once ROOT_PATH . '/vendor/autoload.php';
require_once ROOT_PATH . '/3rdparty/autoload.php';

use gmx\X;
use lib\bootstrap\EngineCustomizer;

X::path(ROOT_PATH);

$isTestKit = filter_var(getenv('GMX_TEST_KIT_ENABLED'), FILTER_VALIDATE_BOOL);

X::loadConfig($isTestKit ? 'tests-worker.yml' : 'base.yml');

EngineCustomizer::register();
