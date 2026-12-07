<?php
use midgard\portable\driver;
use midgard\portable\storage\connection;

$driver = new driver([dirname(__DIR__, 2) . '/__files/membership/'], sys_get_temp_dir(), 'applicationCommandTest');

connection::initialize($driver, ['memory' => true, 'driver' => 'pdo_sqlite'], true);
