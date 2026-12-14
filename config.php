<?php
// PodVet pure-PHP hosting build.
return [
    // 'sqlite' needs no database server. Change to 'mysql' and fill the
    // values below if you prefer a hosted MySQL database instead.
    'db_driver' => 'sqlite',
    'db_path' => dirname(__DIR__).'/podvet-data/podvet.sqlite',

    'db_host' => 'localhost',
    'db_name' => 'parkartechnologies_podvet',
    'db_user' => 'parkartechnologies_podvet',
    'db_pass' => '',
    'db_port' => 3306,

    // Set to true once, visit /install.php, then set back to false.
    'install_enabled' => false,

    'app_name' => 'PodVet',
    'timezone' => 'UTC',
];
