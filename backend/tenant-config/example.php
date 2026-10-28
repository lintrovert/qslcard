<?php
// The operator creates <platform user id>.php here. Never reuse another tenant's credentials.
return [
    'wavelog'=>[
        'site_url'=>'https://your-wavelog.example',
        'base_url'=>'https://your-wavelog.example/api/v2',
        'callsign'=>'',
        'token'=>'',
    ],
    'oqrs'=>[
        'enabled'=>false,
        'station_ids'=>[],
        'database_config'=>__DIR__.'/example-db.php',
    ],
];
