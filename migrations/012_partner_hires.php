<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/tenant_links.php';

/**
 * Booking between businesses. hire_requests, its lines, events and ratings are
 * shared by the two businesses named on the request. Everything else stays with
 * one business. Each step checks first, so it can run again after a failure.
 */
return function (mysqli $mysqli): void {
    $run = function (string $sql) use ($mysqli): void {
        if (!$mysqli->query($sql)) {
            throw new RuntimeException('Partner hire update failed: ' . $mysqli->error);
        }
    };
    $end = ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    $run("CREATE TABLE IF NOT EXISTS hire_requests (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        from_tenant_id INT UNSIGNED NOT NULL,
        to_tenant_id INT UNSIGNED NOT NULL,
        listing_id INT UNSIGNED DEFAULT NULL,
        event_date DATE NOT NULL,
        return_date DATE DEFAULT NULL,
        location_text VARCHAR(255) DEFAULT NULL,
        currency_code VARCHAR(10) NOT NULL,
        status ENUM('open','accepted','declined','withdrawn','cancelled') NOT NULL DEFAULT 'open',
        waiting_tenant_id INT UNSIGNED DEFAULT NULL,
        from_booking_id INT UNSIGNED DEFAULT NULL,
        to_booking_id INT UNSIGNED DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_hire_requests_from (from_tenant_id, status),
        KEY idx_hire_requests_to (to_tenant_id, status),
        CONSTRAINT fk_hire_requests_from FOREIGN KEY (from_tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
        CONSTRAINT fk_hire_requests_to FOREIGN KEY (to_tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
        CONSTRAINT fk_hire_requests_listing FOREIGN KEY (listing_id) REFERENCES marketplace_catalogue(id) ON DELETE SET NULL
    $end");
    $run("CREATE TABLE IF NOT EXISTS hire_request_lines (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        request_id INT UNSIGNED NOT NULL,
        description VARCHAR(150) NOT NULL,
        quantity INT NOT NULL,
        unit_price DECIMAL(14,2) DEFAULT NULL,
        CONSTRAINT fk_hire_lines_request FOREIGN KEY (request_id) REFERENCES hire_requests(id) ON DELETE CASCADE
    $end");
    // Which of its own items or services the owner will send. Never shown to the other business.
    $run("CREATE TABLE IF NOT EXISTS hire_request_stock (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        tenant_id INT UNSIGNED NOT NULL,
        line_id INT UNSIGNED NOT NULL,
        item_id INT UNSIGNED DEFAULT NULL,
        service_id INT UNSIGNED DEFAULT NULL,
        UNIQUE KEY uq_hire_stock_line (line_id),
        CONSTRAINT fk_hire_stock_line FOREIGN KEY (line_id) REFERENCES hire_request_lines(id) ON DELETE CASCADE
    $end");
    $run("CREATE TABLE IF NOT EXISTS hire_request_events (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        request_id INT UNSIGNED NOT NULL,
        tenant_id INT UNSIGNED NOT NULL,
        action_key VARCHAR(20) NOT NULL,
        total DECIMAL(14,2) DEFAULT NULL,
        note VARCHAR(500) DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        CONSTRAINT fk_hire_events_request FOREIGN KEY (request_id) REFERENCES hire_requests(id) ON DELETE CASCADE
    $end");
    $run("CREATE TABLE IF NOT EXISTS hire_ratings (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        request_id INT UNSIGNED NOT NULL,
        from_tenant_id INT UNSIGNED NOT NULL,
        to_tenant_id INT UNSIGNED NOT NULL,
        stars TINYINT UNSIGNED NOT NULL,
        comment VARCHAR(500) DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_hire_ratings_once (request_id, from_tenant_id),
        KEY idx_hire_ratings_to (to_tenant_id),
        CONSTRAINT fk_hire_ratings_request FOREIGN KEY (request_id) REFERENCES hire_requests(id) ON DELETE CASCADE,
        CONSTRAINT fk_hire_ratings_from FOREIGN KEY (from_tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
        CONSTRAINT fk_hire_ratings_to FOREIGN KEY (to_tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
    $end");

    $columns = [
        'marketplace_catalogue' => [
            'item_id' => 'INT UNSIGNED DEFAULT NULL',
            'service_id' => 'INT UNSIGNED DEFAULT NULL',
            'price' => 'DECIMAL(14,2) DEFAULT NULL',
            'min_quantity' => 'INT UNSIGNED NOT NULL DEFAULT 1',
        ],
        'customers' => ['linked_tenant_id' => 'INT UNSIGNED DEFAULT NULL, ADD UNIQUE KEY uq_customers_linked (tenant_id, linked_tenant_id), ADD CONSTRAINT fk_customers_linked FOREIGN KEY (linked_tenant_id) REFERENCES tenants(id) ON DELETE SET NULL'],
        'outsourced_items' => ['hire_request_id' => 'INT UNSIGNED DEFAULT NULL, ADD CONSTRAINT fk_outsourced_hire FOREIGN KEY (hire_request_id) REFERENCES hire_requests(id) ON DELETE SET NULL'],
    ];
    foreach ($columns as $table => $added) {
        foreach ($added as $name => $definition) {
            if ($mysqli->query("SHOW COLUMNS FROM `$table` LIKE '$name'")->num_rows === 0) {
                $run("ALTER TABLE `$table` ADD COLUMN `$name` $definition");
            }
        }
    }

    apply_tenant_links($mysqli);
};
