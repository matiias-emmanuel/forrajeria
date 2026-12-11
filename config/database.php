<?php
declare(strict_types=1);

const DB_HOST = 'localhost';
const DB_PORT = 3307;
const DB_USER = 'root';
const DB_PASS = '';
const DB_NAME = 'forrajeria_db';

function db_connect(): mysqli
{
    $connection = db_try_connect();
    if (!$connection) {
        http_response_code(503);
        echo '⚠ Error de conexión con MySQL.';
        exit;
    }
    return $connection;
}

// CAMBIO: el endpoint offline puede responder con 503 sin terminar el proceso por die().
function db_try_connect(): ?mysqli
{
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

    try {
        $connection = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);
        $connection->set_charset('utf8mb4');
        return $connection;
    } catch (mysqli_sql_exception $exception) {
        return null;
    }
}