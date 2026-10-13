<?php
declare(strict_types=1);

function h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES);
}

function fmon($value): string
{
    return '$ ' . number_format((float)$value, 2, ',', '.');
}

function fcant($value): string
{
    return number_format((float)$value, 2, ',', '.');
}

function run(mysqli $connection, string $sql, string $types = '', array $params = []): mysqli_result|bool
{
    $statement = $connection->prepare($sql);
    if ($types !== '') {
        $statement->bind_param($types, ...$params);
    }
    $statement->execute();
    return $statement->get_result();
}