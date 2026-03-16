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

require_once(__DIR__ . '/../3rdparty/autoload.php');

foreach (glob(__DIR__ . '/../apps/*/vendor/autoload.php') as $autoloadFile) {
    require_once $autoloadFile;
}

foreach (glob(__DIR__ . '/../apps/*/vendor-scoped/autoload.php') as $autoloadFile) {
    require_once $autoloadFile;
}
