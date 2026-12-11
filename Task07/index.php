<?php

declare(strict_types=1);

$dbPath = __DIR__ . '/barbershop.db';
$error = null;
$masters = [];
$services = [];
$selectedMasterId = null;

if (!file_exists($dbPath)) {
    $error = 'База данных не найдена. Выполните: sqlite3 barbershop.db < db_init.sql';
} else {
    try {
        $pdo = new PDO('sqlite:' . $dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        $masters = $pdo->query(
            'SELECT id, full_name FROM masters ORDER BY full_name'
        )->fetchAll();

        $validIds = array_column($masters, 'id');

        if (isset($_GET['master_id']) && $_GET['master_id'] !== '') {
            $raw = $_GET['master_id'];
            if (ctype_digit((string) $raw) && in_array((int) $raw, $validIds, true)) {
                $selectedMasterId = (int) $raw;
            }
        }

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
        $stmt->bindValue(
            ':master_id',
            $selectedMasterId,
            $selectedMasterId === null ? PDO::PARAM_NULL : PDO::PARAM_INT
        );
        $stmt->execute();
        $services = $stmt->fetchAll();
    } catch (PDOException $e) {
        $error = 'Ошибка БД: ' . $e->getMessage();
    }
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Оказанные услуги — парикмахерская</title>
    <style>
        body { font-family: system-ui, sans-serif; max-width: 960px; margin: 2rem auto; padding: 0 1rem; }
        h1 { font-size: 1.4rem; }
        form { margin-bottom: 1.5rem; }
        select, button { padding: 0.4rem 0.6rem; font-size: 1rem; }
        table { border-collapse: collapse; width: 100%; }
        th, td { border: 1px solid #ccc; padding: 0.5rem 0.75rem; text-align: left; }
        th { background: #f0f0f0; }
        tr:nth-child(even) { background: #fafafa; }
        .error { color: #b00020; }
        .empty { color: #666; }
    </style>
</head>
<body>
    <h1>Список оказанных услуг</h1>

    <?php if ($error !== null): ?>
        <p class="error"><?= htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>
    <?php else: ?>

        <form method="get" action="">
            <label for="master_id">Мастер:</label>
            <select name="master_id" id="master_id">
                <option value="">— все мастера —</option>
                <?php foreach ($masters as $master): ?>
                    <option
                        value="<?= (int) $master['id'] ?>"
                        <?php if ($selectedMasterId === (int) $master['id']): ?>selected<?php endif; ?>
                    >
                        [<?= (int) $master['id'] ?>]
                        <?= htmlspecialchars($master['full_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <button type="submit">Показать</button>
        </form>

        <?php if ($services === []): ?>
            <p class="empty">Нет оказанных услуг по выбранному фильтру.</p>
        <?php else: ?>
            <table>
                <thead>
                    <tr>
                        <th>№ мастера</th>
                        <th>ФИО</th>
                        <th>Дата работы</th>
                        <th>Услуга</th>
                        <th>Стоимость</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($services as $row): ?>
                        <tr>
                            <td><?= (int) $row['master_id'] ?></td>
                            <td><?= htmlspecialchars($row['full_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($row['work_date'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($row['service_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></td>
                            <td><?= number_format((float) $row['price'], 2, '.', '') ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <p>Всего записей: <?= count($services) ?></p>
        <?php endif; ?>

    <?php endif; ?>
</body>
</html>
