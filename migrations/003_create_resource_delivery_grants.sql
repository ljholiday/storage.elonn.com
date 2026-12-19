CREATE TABLE storage_resource_delivery_grants (
    resource_id VARCHAR(160) NOT NULL,
    authorizing_service VARCHAR(120) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (resource_id, authorizing_service),
    FOREIGN KEY (resource_id) REFERENCES storage_resources (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
