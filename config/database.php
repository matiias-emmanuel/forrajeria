<?php
declare(strict_types=1);

const DB_HOST = 'sql113.infinityfree.com';
const DB_PORT = 3306;
const DB_USER = 'if0_42808353';
const DB_PASS = 'On8qOUnPyEbJ';
const DB_NAME = 'if0_42808353_forrajeria_db';

function db_connect(): mysqli
{
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

    try {
        $connection = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);
        $connection->set_charset('utf8mb4');
        return $connection;
    } catch (mysqli_sql_exception $exception) {
        die('⚠ Error de conexión con MySQL.');
    }
}