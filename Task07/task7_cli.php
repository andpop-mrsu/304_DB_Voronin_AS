#!/usr/bin/env php
<?php

declare(strict_types=1);

$dbPath = __DIR__ . '/barbershop.db';

if (!file_exists($dbPath)) {
    fwrite(STDERR, "База данных не найдена: {$dbPath}\n");
    fwrite(STDERR, "Создайте её: sqlite3 barbershop.db < db_init.sql\n");
    exit(1);
}

try {
    $pdo = new PDO('sqlite:' . $dbPath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (PDOException $e) {
    fwrite(STDERR, 'Ошибка подключения к БД: ' . $e->getMessage() . "\n");
    exit(1);
}

// Список мастеров из БД (не захардкожен)
$mastersStmt = $pdo->query(
    'SELECT id, full_name FROM masters ORDER BY full_name'
);
$masters = $mastersStmt->fetchAll();
$validIds = array_column($masters, 'id');

echo "Мастера в базе:\n";
foreach ($masters as $master) {
    echo "  [{$master['id']}] {$master['full_name']}\n";
}
echo "\nВведите номер мастера (Enter — все): ";

$input = trim(fgets(STDIN) ?: '');

$masterId = null;
if ($input !== '') {
    if (!ctype_digit($input)) {
        fwrite(STDERR, "Ошибка: номер должен быть целым числом.\n");
        exit(1);
    }
    $masterId = (int) $input;
    if (!in_array($masterId, $validIds, true)) {
        fwrite(STDERR, "Ошибка: мастер с номером {$masterId} не найден.\n");
        exit(1);
    }
}

// Оказанные услуги: completed + appointment_services
$sql = "
    SELECT
        m.id AS master_id,
        m.full_name,
        date(a.appointment_datetime) AS work_date,
        s.name AS service_name,
        aps.price_at_time AS price
    FROM appointment_services aps
    JOIN appointments a ON a.id = aps.appointment_id
    JOIN masters m ON m.id = a.master_id
    JOIN services s ON s.id = aps.service_id
    WHERE a.status = 'completed'
      AND (:master_id IS NULL OR m.id = :master_id)
    ORDER BY m.full_name, a.appointment_datetime
";

$stmt = $pdo->prepare($sql);
$stmt->bindValue(':master_id', $masterId, $masterId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
$stmt->execute();
$rows = $stmt->fetchAll();

printTable($rows);

/**
 * Таблица с псевдографикой.
 *
 * @param list<array{master_id:int,full_name:string,work_date:string,service_name:string,price:float}> $rows
 */
function printTable(array $rows): void
{
    $headers = ['№', 'ФИО мастера', 'Дата', 'Услуга', 'Стоимость'];
    $data = [];
    foreach ($rows as $row) {
        $data[] = [
            (string) $row['master_id'],
            $row['full_name'],
            $row['work_date'],
            $row['service_name'],
            number_format((float) $row['price'], 2, '.', ''),
        ];
    }

    if ($data === []) {
        echo "\nНет оказанных услуг по выбранному фильтру.\n";
        return;
    }

    $widths = [];
    foreach ($headers as $i => $header) {
        $widths[$i] = mb_strlen($header);
    }
    foreach ($data as $row) {
        foreach ($row as $i => $cell) {
            $widths[$i] = max($widths[$i], mb_strlen($cell));
        }
    }

    $sep = '+' . implode('+', array_map(static fn(int $w): string => str_repeat('-', $w + 2), $widths)) . '+';

    echo "\n" . $sep . "\n";
    echo '|';
    foreach ($headers as $i => $header) {
        echo ' ' . padUtf8($header, $widths[$i]) . ' |';
    }
    echo "\n" . $sep . "\n";

    foreach ($data as $row) {
        echo '|';
        foreach ($row as $i => $cell) {
            echo ' ' . padUtf8($cell, $widths[$i]) . ' |';
        }
        echo "\n";
    }
    echo $sep . "\n";
    echo 'Всего записей: ' . count($data) . "\n";
}

/** Аналог str_pad с поддержкой UTF-8. */
function padUtf8(string $string, int $length, string $pad = ' '): string
{
    $padLen = $length - mb_strlen($string);
    if ($padLen <= 0) {
        return $string;
    }
    return $string . str_repeat($pad, $padLen);
}
