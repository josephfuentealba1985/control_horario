<?php
declare(strict_types=1);
return [
"CREATE TABLE IF NOT EXISTS ch_responsibles (
 user_id INT UNSIGNED NOT NULL, manager_id INT UNSIGNED NOT NULL,
 PRIMARY KEY(user_id,manager_id), INDEX manager_workers(manager_id,user_id),
 FOREIGN KEY(user_id) REFERENCES ch_users(id), FOREIGN KEY(manager_id) REFERENCES ch_users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"INSERT IGNORE INTO ch_schema_versions(version,applied_at) VALUES(5,UTC_TIMESTAMP())"
];
