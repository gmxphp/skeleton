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

use gmx\X;

X::set([
    'gmx.error.show' => true,
    'gmx.http.add_method_options' => true,
    'gmx.http.content_length' => true,
]);

X::loadApps();
X::run();
