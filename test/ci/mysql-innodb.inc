<?php
$config = require __DIR__ . '/mysql.inc';
$config['defaultTableOptions']['engine'] = 'InnoDB';
return $config;
