<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/tenant_links.php';

return function (mysqli $mysqli): void {
    apply_tenant_links($mysqli);
};
