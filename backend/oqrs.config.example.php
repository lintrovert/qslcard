<?php
return [
    'enabled' => false,
    // Only these station IDs may receive requests; each must have OQRS enabled in Wavelog.
    'station_ids' => [],
    'database_config' => __DIR__ . '/wavelog-db.config.php',
];
