<?php

declare(strict_types=1);

session_start();
require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/helpers.php';

try {
    $pdo = getDatabase();
} catch (Throwable $e) {
    http_response_code(500);
    ?>
    <!DOCTYPE html>
    <html lang="ru">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Парикмахерская</title>
        <link rel="stylesheet" href="style.css">
    </head>
    <body>
        <main class="container">
            <h1>Парикмахерская</h1>
            <p class="notice error">Не удалось подключиться к базе данных: <?= h($e->getMessage()) ?></p>
            <p>Проверьте наличие файла <code>Task08/data/barbershop.db</code> и расширения PHP PDO_SQLITE.</p>
        </main>
    </body>
    </html>
    <?php
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = (string) $_SESSION['csrf_token'];

$specializations = [
    'male' => 'Мужские',
    'female' => 'Женские',
    'universal' => 'Универсал',
];
$weekdays = [
    1 => 'Понедельник',
    2 => 'Вторник',
    3 => 'Среда',
    4 => 'Четверг',
    5 => 'Пятница',
    6 => 'Суббота',
    7 => 'Воскресенье',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals($csrfToken, (string) ($_POST['csrf_token'] ?? ''))) {
            throw new RuntimeException('Срок действия формы истёк. Обновите страницу и повторите действие.');
        }

        $action = (string) ($_POST['action'] ?? '');

        switch ($action) {
            case 'create_master':
            case 'update_master':
                [$name, $phone, $specialization, $salaryPercent] = validateMasterData($_POST);
                $activeValue = postString('is_active');
                if (!in_array($activeValue, ['0', '1'], true)) {
                    throw new InvalidArgumentException('Выберите корректный статус мастера.');
                }
                $isActive = (int) $activeValue;
                $fireDate = postString('fire_date');
                if ($isActive === 1) {
                    $fireDate = null;
                } else {
                    if ($fireDate === '') {
                        $fireDate = date('Y-m-d');
                    }
                    if (!validDate($fireDate)) {
                        throw new InvalidArgumentException('Укажите корректную дату увольнения.');
                    }
                }

                if ($action === 'create_master') {
                    $stmt = $pdo->prepare(
                        'INSERT INTO masters (full_name, phone, specialization, salary_percent, is_active, fire_date)
                         VALUES (:full_name, :phone, :specialization, :salary_percent, :is_active, :fire_date)'
                    );
                    $stmt->execute([
                        ':full_name' => $name,
                        ':phone' => $phone,
                        ':specialization' => $specialization,
                        ':salary_percent' => $salaryPercent,
                        ':is_active' => $isActive,
                        ':fire_date' => $fireDate,
                    ]);
                    setFlash('success', 'Мастер добавлен.');
                } else {
                    $masterId = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
                    if ($masterId === false || $masterId === null || $masterId <= 0) {
                        throw new InvalidArgumentException('Некорректный номер мастера.');
                    }
                    $stmt = $pdo->prepare(
                        'UPDATE masters
                         SET full_name = :full_name,
                             phone = :phone,
                             specialization = :specialization,
                             salary_percent = :salary_percent,
                             is_active = :is_active,
                             fire_date = :fire_date
                         WHERE id = :id'
                    );
                    $stmt->execute([
                        ':full_name' => $name,
                        ':phone' => $phone,
                        ':specialization' => $specialization,
                        ':salary_percent' => $salaryPercent,
                        ':is_active' => $isActive,
                        ':fire_date' => $fireDate,
                        ':id' => $masterId,
                    ]);
                    setFlash('success', 'Данные мастера сохранены.');
                }
                redirectTo();
                break;

            case 'delete_master':
                $masterId = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
                if ($masterId === false || $masterId === null || $masterId <= 0) {
                    throw new InvalidArgumentException('Некорректный номер мастера.');
                }
                $checkStmt = $pdo->prepare(
                    'SELECT
                        (SELECT COUNT(*) FROM schedule WHERE master_id = :schedule_master_id)
                        +
                        (SELECT COUNT(*) FROM appointments WHERE master_id = :appointment_master_id)
                     AS related_count'
                );
                $checkStmt->execute([
                    ':schedule_master_id' => $masterId,
                    ':appointment_master_id' => $masterId,
                ]);
                $relatedCount = (int) $checkStmt->fetchColumn();

                if ($relatedCount > 0) {
                    $stmt = $pdo->prepare(
                        "UPDATE masters
                         SET is_active = 0, fire_date = COALESCE(fire_date, date('now'))
                         WHERE id = :id"
                    );
                    $stmt->execute([':id' => $masterId]);
                    setFlash('success', 'У мастера есть график или записи. Он отмечен как неработающий, история сохранена.');
                } else {
                    $stmt = $pdo->prepare('DELETE FROM masters WHERE id = :id');
                    $stmt->execute([':id' => $masterId]);
                    setFlash('success', 'Мастер удалён.');
                }
                redirectTo();
                break;

            case 'create_schedule':
            case 'update_schedule':
                $masterId = filter_var($_POST['master_id'] ?? null, FILTER_VALIDATE_INT);
                $weekday = filter_var($_POST['weekday'] ?? null, FILTER_VALIDATE_INT);
                $startTime = postString('start_time');
                $endTime = postString('end_time');
                if ($masterId === false || $masterId === null || $masterId <= 0) {
                    throw new InvalidArgumentException('Не выбран мастер.');
                }
                if ($weekday === false || $weekday === null || $weekday < 1 || $weekday > 7) {
                    throw new InvalidArgumentException('Выберите день недели.');
                }
                if (!validTime($startTime) || !validTime($endTime) || $startTime >= $endTime) {
                    throw new InvalidArgumentException('Время начала должно быть меньше времени окончания.');
                }

                if ($action === 'create_schedule') {
                    $stmt = $pdo->prepare(
                        'INSERT INTO schedule (master_id, weekday, start_time, end_time)
                         VALUES (:master_id, :weekday, :start_time, :end_time)'
                    );
                    $stmt->execute([
                        ':master_id' => $masterId,
                        ':weekday' => $weekday,
                        ':start_time' => $startTime,
                        ':end_time' => $endTime,
                    ]);
                    setFlash('success', 'Рабочее время добавлено.');
                } else {
                    $scheduleId = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
                    if ($scheduleId === false || $scheduleId === null || $scheduleId <= 0) {
                        throw new InvalidArgumentException('Некорректная запись графика.');
                    }
                    $stmt = $pdo->prepare(
                        'UPDATE schedule
                         SET weekday = :weekday, start_time = :start_time, end_time = :end_time
                         WHERE id = :id AND master_id = :master_id'
                    );
                    $stmt->execute([
                        ':weekday' => $weekday,
                        ':start_time' => $startTime,
                        ':end_time' => $endTime,
                        ':id' => $scheduleId,
                        ':master_id' => $masterId,
                    ]);
                    setFlash('success', 'Рабочее время изменено.');
                }
                redirectTo('?page=schedule&master_id=' . $masterId);
                break;

            case 'delete_schedule':
                $scheduleId = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
                $masterId = filter_var($_POST['master_id'] ?? null, FILTER_VALIDATE_INT);
                if ($scheduleId === false || $scheduleId === null || $scheduleId <= 0
                    || $masterId === false || $masterId === null || $masterId <= 0) {
                    throw new InvalidArgumentException('Некорректная запись графика.');
                }
                $stmt = $pdo->prepare('DELETE FROM schedule WHERE id = :id AND master_id = :master_id');
                $stmt->execute([':id' => $scheduleId, ':master_id' => $masterId]);
                setFlash('success', 'Рабочее время удалено.');
                redirectTo('?page=schedule&master_id=' . $masterId);
                break;

            case 'create_appointment':
                $serviceId = filter_var($_POST['service_id'] ?? null, FILTER_VALIDATE_INT);
                $masterId = filter_var($_POST['master_id'] ?? null, FILTER_VALIDATE_INT);
                $date = postString('date');
                $time = postString('time');
                $clientName = postString('client_name');
                $clientPhone = postString('client_phone');
                $clientGender = (string) ($_POST['client_gender'] ?? '');

                if ($serviceId === false || $serviceId === null || $serviceId <= 0
                    || $masterId === false || $masterId === null || $masterId <= 0) {
                    throw new InvalidArgumentException('Выберите услугу и мастера.');
                }
                if (!validDate($date) || $date < date('Y-m-d')) {
                    throw new InvalidArgumentException('Выберите сегодняшнюю или будущую дату.');
                }
                if (!validTime($time)) {
                    throw new InvalidArgumentException('Выберите корректное время.');
                }
                if ($clientName === '') {
                    throw new InvalidArgumentException('Укажите ФИО клиента.');
                }
                if (!in_array($clientGender, ['male', 'female'], true)) {
                    throw new InvalidArgumentException('Укажите пол клиента.');
                }

                $serviceStmt = $pdo->prepare('SELECT * FROM services WHERE id = :id');
                $serviceStmt->execute([':id' => $serviceId]);
                $service = $serviceStmt->fetch();
                if (!$service) {
                    throw new InvalidArgumentException('Выбранная услуга не найдена.');
                }
                if ($service['for_gender'] !== 'both' && $service['for_gender'] !== $clientGender) {
                    throw new InvalidArgumentException('Выбранная услуга не подходит для указанного пола клиента.');
                }

                $eligibleMasters = getEligibleMasters($pdo, $serviceId);
                $eligibleIds = array_map(static fn(array $row): int => (int) $row['id'], $eligibleMasters);
                if (!in_array((int) $masterId, $eligibleIds, true)) {
                    throw new InvalidArgumentException('Этот мастер не оказывает выбранную услугу или не работает в данный момент.');
                }

                $appointmentDateTime = new DateTime($date . ' ' . $time);
                if ($appointmentDateTime <= new DateTime()) {
                    throw new InvalidArgumentException('Нельзя записаться на прошедшее время.');
                }

                $pdo->beginTransaction();
                $availableSlots = getAvailableSlots($pdo, (int) $masterId, $date, (int) $service['duration_min']);
                if (!in_array($time, $availableSlots, true)) {
                    throw new InvalidArgumentException('Это время уже занято или мастер в это время не работает. Выберите другой интервал.');
                }

                $clientStmt = $pdo->prepare(
                    'INSERT INTO clients (full_name, phone, gender) VALUES (:full_name, :phone, :gender)'
                );
                $clientStmt->execute([
                    ':full_name' => $clientName,
                    ':phone' => $clientPhone !== '' ? $clientPhone : null,
                    ':gender' => $clientGender,
                ]);
                $clientId = (int) $pdo->lastInsertId();

                $appointmentStmt = $pdo->prepare(
                    "INSERT INTO appointments (client_id, master_id, appointment_datetime, status)
                     VALUES (:client_id, :master_id, :appointment_datetime, 'scheduled')"
                );
                $appointmentStmt->execute([
                    ':client_id' => $clientId,
                    ':master_id' => $masterId,
                    ':appointment_datetime' => $date . ' ' . $time,
                ]);
                $appointmentId = (int) $pdo->lastInsertId();

                $serviceInsert = $pdo->prepare(
                    'INSERT INTO appointment_services (appointment_id, service_id, price_at_time)
                     VALUES (:appointment_id, :service_id, :price)'
                );
                $serviceInsert->execute([
                    ':appointment_id' => $appointmentId,
                    ':service_id' => $serviceId,
                    ':price' => $service['price'],
                ]);
                $pdo->commit();

                setFlash('success', 'Предварительная запись создана.');
                redirectTo('?page=booking');
                break;

            default:
                throw new InvalidArgumentException('Неизвестное действие.');
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($e instanceof PDOException && str_contains(strtolower($e->getMessage()), 'foreign key')) {
            setFlash('error', 'Нельзя удалить мастера, для которого уже есть график или записи. Чтобы сохранить историю, измените его статус на «Не работает».');
        } else {
            setFlash('error', $e->getMessage());
        }

        $returnPage = (string) ($_POST['return_page'] ?? 'home');
        $returnMasterId = filter_var($_POST['master_id'] ?? null, FILTER_VALIDATE_INT);
        if ($returnPage === 'schedule' && $returnMasterId !== false && $returnMasterId !== null) {
            redirectTo('?page=schedule&master_id=' . $returnMasterId);
        }
        if ($returnPage === 'booking') {
            $serviceId = filter_var($_POST['service_id'] ?? null, FILTER_VALIDATE_INT);
            $masterId = filter_var($_POST['master_id'] ?? null, FILTER_VALIDATE_INT);
            $date = rawurlencode((string) ($_POST['date'] ?? ''));
            $query = '?page=booking';
            if ($serviceId !== false && $serviceId !== null) {
                $query .= '&service_id=' . $serviceId;
            }
            if ($masterId !== false && $masterId !== null) {
                $query .= '&master_id=' . $masterId;
            }
            if ($date !== '') {
                $query .= '&date=' . $date;
            }
            redirectTo($query);
        }
        if ($returnPage === 'master_form') {
            $masterId = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
            redirectTo('?page=master_form' . ($masterId !== false && $masterId !== null ? '&id=' . $masterId : ''));
        }
        if ($returnPage === 'schedule_form' && $returnMasterId !== false && $returnMasterId !== null) {
            redirectTo('?page=schedule_form&master_id=' . $returnMasterId);
        }
        redirectTo();
    }
}

$flash = getFlash();
$page = (string) ($_GET['page'] ?? 'home');
$allowedPages = ['home', 'master_form', 'master_delete', 'schedule', 'schedule_form', 'works', 'booking'];
if (!in_array($page, $allowedPages, true)) {
    $page = 'home';
}

$masters = $pdo->query(
    "SELECT * FROM masters
     ORDER BY CASE
         WHEN instr(full_name, ' ') > 0 THEN substr(full_name, 1, instr(full_name, ' ') - 1)
         ELSE full_name
     END, full_name"
)->fetchAll();

$masterId = filter_var($_GET['master_id'] ?? null, FILTER_VALIDATE_INT);
$masterId = $masterId === false ? null : $masterId;
$master = null;
if (isset($_GET['id'])) {
    $requestedId = filter_var($_GET['id'], FILTER_VALIDATE_INT);
    if ($requestedId !== false && $requestedId !== null && $requestedId > 0) {
        $stmt = $pdo->prepare('SELECT * FROM masters WHERE id = :id');
        $stmt->execute([':id' => $requestedId]);
        $master = $stmt->fetch() ?: null;
    }
}

$services = $pdo->query('SELECT * FROM services ORDER BY name')->fetchAll();
$selectedServiceId = filter_var($_GET['service_id'] ?? null, FILTER_VALIDATE_INT);
$selectedServiceId = ($selectedServiceId === false || $selectedServiceId === null || $selectedServiceId <= 0)
    ? null
    : $selectedServiceId;
$selectedService = null;
if ($selectedServiceId !== null) {
    $stmt = $pdo->prepare('SELECT * FROM services WHERE id = :id');
    $stmt->execute([':id' => $selectedServiceId]);
    $selectedService = $stmt->fetch() ?: null;
    if (!$selectedService) {
        $selectedServiceId = null;
    }
}

$bookingDate = (string) ($_GET['date'] ?? date('Y-m-d', strtotime('+1 day')));
if (!validDate($bookingDate)) {
    $bookingDate = date('Y-m-d', strtotime('+1 day'));
}
$eligibleMasters = $selectedServiceId !== null ? getEligibleMasters($pdo, $selectedServiceId) : [];
$selectedBookingMasterId = filter_var($_GET['master_id'] ?? null, FILTER_VALIDATE_INT);
$selectedBookingMasterId = ($selectedBookingMasterId === false || $selectedBookingMasterId === null || $selectedBookingMasterId <= 0)
    ? null
    : $selectedBookingMasterId;
$eligibleMasterIds = array_map(static fn(array $row): int => (int) $row['id'], $eligibleMasters);
if ($selectedBookingMasterId !== null && !in_array($selectedBookingMasterId, $eligibleMasterIds, true)) {
    $selectedBookingMasterId = null;
}
$selectedBookingMasterName = null;
foreach ($eligibleMasters as $eligibleMaster) {
    if ((int) $eligibleMaster['id'] === $selectedBookingMasterId) {
        $selectedBookingMasterName = (string) $eligibleMaster['full_name'];
        break;
    }
}
$availableSlots = [];
if ($selectedService !== null && $selectedBookingMasterId !== null && $bookingDate >= date('Y-m-d')) {
    $availableSlots = getAvailableSlots(
        $pdo,
        $selectedBookingMasterId,
        $bookingDate,
        (int) $selectedService['duration_min']
    );
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Парикмахерская</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<main class="container">
    <header class="header">
        <h1>Парикмахерская</h1>
        <nav>
            <a href="index.php">Мастера</a>
            <a href="index.php?page=booking">Предварительная запись</a>
        </nav>
    </header>

    <?php if ($flash !== null): ?>
        <p class="notice <?= h($flash['type']) ?>"><?= h($flash['message']) ?></p>
    <?php endif; ?>

    <?php if ($page === 'home'): ?>
        <h2>Мастера</h2>
        <?php if ($masters === []): ?>
            <p class="muted">Список мастеров пуст.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table>
                    <thead>
                    <tr>
                        <th>№</th>
                        <th>ФИО</th>
                        <th>Телефон</th>
                        <th>Специализация</th>
                        <th>Статус</th>
                        <th>Действия</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($masters as $row): ?>
                        <tr>
                            <td><?= (int) $row['id'] ?></td>
                            <td><?= h($row['full_name']) ?></td>
                            <td><?= h($row['phone'] ?? '—') ?></td>
                            <td><?= h($specializations[$row['specialization']] ?? $row['specialization']) ?></td>
                            <td><?= (int) $row['is_active'] === 1 ? 'Работает' : 'Не работает' ?></td>
                            <td class="actions">
                                <a href="index.php?page=master_form&amp;id=<?= (int) $row['id'] ?>">Редактировать</a>
                                <a href="index.php?page=master_delete&amp;id=<?= (int) $row['id'] ?>">Удалить</a>
                                <a href="index.php?page=schedule&amp;master_id=<?= (int) $row['id'] ?>">График</a>
                                <a href="index.php?page=works&amp;master_id=<?= (int) $row['id'] ?>">Выполненные работы</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <p class="buttons"><a class="button" href="index.php?page=master_form">Добавить мастера</a></p>

    <?php elseif ($page === 'master_form'): ?>
        <?php if (isset($_GET['id']) && $master === null): ?>
            <p class="notice error">Мастер не найден.</p>
            <p><a href="index.php">Вернуться к списку</a></p>
        <?php else: ?>
            <h2><?= $master ? 'Редактирование мастера' : 'Добавление мастера' ?></h2>
            <form method="post" class="form">
                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                <input type="hidden" name="action" value="<?= $master ? 'update_master' : 'create_master' ?>">
                <input type="hidden" name="return_page" value="master_form">
                <?php if ($master): ?>
                    <input type="hidden" name="id" value="<?= (int) $master['id'] ?>">
                <?php endif; ?>

                <label>ФИО мастера
                    <input type="text" name="full_name" required maxlength="200" value="<?= h($master['full_name'] ?? '') ?>">
                </label>
                <label>Телефон
                    <input type="text" name="phone" maxlength="40" value="<?= h($master['phone'] ?? '') ?>">
                </label>
                <label>Специализация
                    <select name="specialization" required>
                        <?php foreach ($specializations as $key => $label): ?>
                            <option value="<?= h($key) ?>" <?= ($master['specialization'] ?? 'universal') === $key ? 'selected' : '' ?>><?= h($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Процент от выручки
                    <input type="number" name="salary_percent" min="0.01" max="100" step="0.01" required value="<?= h($master['salary_percent'] ?? '40') ?>">
                </label>
                <label>Статус
                    <select name="is_active">
                        <option value="1" <?= (int) ($master['is_active'] ?? 1) === 1 ? 'selected' : '' ?>>Работает</option>
                        <option value="0" <?= (int) ($master['is_active'] ?? 1) === 0 ? 'selected' : '' ?>>Не работает</option>
                    </select>
                </label>
                <label>Дата увольнения (для неработающего мастера)
                    <input type="date" name="fire_date" value="<?= h($master['fire_date'] ?? '') ?>">
                </label>
                <div class="form-actions">
                    <button type="submit" class="button">Сохранить</button>
                    <a href="index.php" class="button secondary">Отмена</a>
                </div>
            </form>
        <?php endif; ?>

    <?php elseif ($page === 'master_delete'): ?>
        <?php if ($master === null): ?>
            <p class="notice error">Мастер не найден.</p>
        <?php else: ?>
            <h2>Удаление мастера</h2>
            <p>Удалить мастера <strong><?= h($master['full_name']) ?></strong>?</p>
            <p class="muted">Если у мастера есть график или записи, он будет отмечен как неработающий, а история останется в базе данных. Мастер без связанных данных будет удалён полностью.</p>
            <form method="post" class="inline-form">
                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                <input type="hidden" name="action" value="delete_master">
                <input type="hidden" name="id" value="<?= (int) $master['id'] ?>">
                <button type="submit" class="button danger">Удалить</button>
                <a href="index.php" class="button secondary">Отмена</a>
            </form>
        <?php endif; ?>

    <?php elseif ($page === 'schedule'): ?>
        <?php
        $scheduleMaster = null;
        if ($masterId !== null && $masterId > 0) {
            $stmt = $pdo->prepare('SELECT * FROM masters WHERE id = :id');
            $stmt->execute([':id' => $masterId]);
            $scheduleMaster = $stmt->fetch() ?: null;
        }
        ?>
        <?php if ($scheduleMaster === null): ?>
            <p class="notice error">Мастер не найден.</p>
        <?php else: ?>
            <h2>График работы: <?= h($scheduleMaster['full_name']) ?></h2>
            <?php
            $stmt = $pdo->prepare(
                'SELECT * FROM schedule WHERE master_id = :master_id ORDER BY weekday, start_time'
            );
            $stmt->execute([':master_id' => $masterId]);
            $scheduleRows = $stmt->fetchAll();
            ?>
            <?php if ($scheduleRows === []): ?>
                <p class="muted">График пока не задан.</p>
            <?php else: ?>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>День недели</th><th>Начало</th><th>Окончание</th><th>Действия</th></tr></thead>
                        <tbody>
                        <?php foreach ($scheduleRows as $scheduleRow): ?>
                            <tr>
                                <td><?= h($weekdays[(int) $scheduleRow['weekday']] ?? '') ?></td>
                                <td><?= h($scheduleRow['start_time']) ?></td>
                                <td><?= h($scheduleRow['end_time']) ?></td>
                                <td class="actions">
                                    <a href="index.php?page=schedule_form&amp;master_id=<?= (int) $masterId ?>&amp;id=<?= (int) $scheduleRow['id'] ?>">Редактировать</a>
                                    <form method="post" class="inline-form" onsubmit="return confirm('Удалить эту запись графика?');">
                                        <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                        <input type="hidden" name="action" value="delete_schedule">
                                        <input type="hidden" name="return_page" value="schedule">
                                        <input type="hidden" name="master_id" value="<?= (int) $masterId ?>">
                                        <input type="hidden" name="id" value="<?= (int) $scheduleRow['id'] ?>">
                                        <button type="submit" class="link-button">Удалить</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <p class="buttons">
                <a class="button" href="index.php?page=schedule_form&amp;master_id=<?= (int) $masterId ?>">Добавить рабочее время</a>
                <a class="button secondary" href="index.php">К списку мастеров</a>
            </p>
        <?php endif; ?>

    <?php elseif ($page === 'schedule_form'): ?>
        <?php
        $scheduleMaster = null;
        $scheduleRow = null;
        if ($masterId !== null && $masterId > 0) {
            $stmt = $pdo->prepare('SELECT * FROM masters WHERE id = :id');
            $stmt->execute([':id' => $masterId]);
            $scheduleMaster = $stmt->fetch() ?: null;
        }
        $scheduleId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
        if ($scheduleId !== false && $scheduleId !== null && $scheduleId > 0 && $masterId !== null) {
            $stmt = $pdo->prepare('SELECT * FROM schedule WHERE id = :id AND master_id = :master_id');
            $stmt->execute([':id' => $scheduleId, ':master_id' => $masterId]);
            $scheduleRow = $stmt->fetch() ?: null;
        }
        ?>
        <?php if ($scheduleMaster === null): ?>
            <p class="notice error">Мастер не найден.</p>
        <?php else: ?>
            <h2><?= $scheduleRow ? 'Редактирование графика' : 'Добавление рабочего времени' ?></h2>
            <p>Мастер: <strong><?= h($scheduleMaster['full_name']) ?></strong></p>
            <form method="post" class="form">
                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                <input type="hidden" name="action" value="<?= $scheduleRow ? 'update_schedule' : 'create_schedule' ?>">
                <input type="hidden" name="return_page" value="schedule_form">
                <input type="hidden" name="master_id" value="<?= (int) $masterId ?>">
                <?php if ($scheduleRow): ?>
                    <input type="hidden" name="id" value="<?= (int) $scheduleRow['id'] ?>">
                <?php endif; ?>
                <label>День недели
                    <select name="weekday" required>
                        <?php foreach ($weekdays as $key => $label): ?>
                            <option value="<?= $key ?>" <?= (int) ($scheduleRow['weekday'] ?? 1) === $key ? 'selected' : '' ?>><?= h($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Время начала
                    <input type="time" name="start_time" required value="<?= h($scheduleRow['start_time'] ?? '09:00') ?>">
                </label>
                <label>Время окончания
                    <input type="time" name="end_time" required value="<?= h($scheduleRow['end_time'] ?? '18:00') ?>">
                </label>
                <div class="form-actions">
                    <button type="submit" class="button">Сохранить</button>
                    <a href="index.php?page=schedule&amp;master_id=<?= (int) $masterId ?>" class="button secondary">Отмена</a>
                </div>
            </form>
        <?php endif; ?>

    <?php elseif ($page === 'works'): ?>
        <?php if ($masterId === null || $masterId <= 0): ?>
            <p class="notice error">Не выбран мастер.</p>
        <?php else: ?>
            <?php
            $stmt = $pdo->prepare('SELECT id, full_name FROM masters WHERE id = :id');
            $stmt->execute([':id' => $masterId]);
            $worksMaster = $stmt->fetch();
            $works = [];
            if ($worksMaster) {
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
                $stmt->bindValue(':master_id', $masterId, PDO::PARAM_INT);
                $stmt->execute();
                $works = $stmt->fetchAll();
            }
            ?>
            <?php if (!$worksMaster): ?>
                <p class="notice error">Мастер не найден.</p>
            <?php else: ?>
                <h2>Выполненные работы: <?= h($worksMaster['full_name']) ?></h2>
                <?php if ($works === []): ?>
                    <p class="muted">У мастера пока нет выполненных работ.</p>
                <?php else: ?>
                    <div class="table-wrap">
                        <table>
                            <thead><tr><th>Дата</th><th>Услуга</th><th>Стоимость</th></tr></thead>
                            <tbody>
                            <?php foreach ($works as $work): ?>
                                <tr>
                                    <td><?= h($work['work_date']) ?></td>
                                    <td><?= h($work['service_name']) ?></td>
                                    <td><?= number_format((float) $work['price'], 2, '.', ' ') ?> руб.</td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <p><strong>Всего услуг:</strong> <?= count($works) ?></p>
                <?php endif; ?>
                <p><a href="index.php">К списку мастеров</a></p>
            <?php endif; ?>
        <?php endif; ?>

    <?php elseif ($page === 'booking'): ?>
        <h2>Предварительная запись</h2>
        <form method="get" class="form booking-filter">
            <input type="hidden" name="page" value="booking">

            <label>Услуга
                <select name="service_id" required>
                    <option value="">Выберите услугу</option>
                    <?php foreach ($services as $serviceRow): ?>
                        <option value="<?= (int) $serviceRow['id'] ?>" <?= $selectedServiceId === (int) $serviceRow['id'] ? 'selected' : '' ?>>
                            <?= h($serviceRow['name']) ?> (<?= (int) $serviceRow['duration_min'] ?> мин., <?= number_format((float) $serviceRow['price'], 2, '.', ' ') ?> руб.)
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>

            <label>Дата записи
                <input type="date" name="date" min="<?= h(date('Y-m-d')) ?>" value="<?= h($bookingDate) ?>" required>
            </label>

            <?php if ($selectedService !== null): ?>
                <label>Мастер
                    <select name="master_id" required>
                        <option value="">Выберите мастера</option>
                        <?php foreach ($eligibleMasters as $eligibleMaster): ?>
                            <option value="<?= (int) $eligibleMaster['id'] ?>" <?= $selectedBookingMasterId === (int) $eligibleMaster['id'] ? 'selected' : '' ?>>
                                <?= h($eligibleMaster['full_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <?php if ($eligibleMasters === []): ?>
                    <p class="muted">Нет работающих мастеров с подходящей специализацией.</p>
                <?php endif; ?>
            <?php endif; ?>

            <button type="submit" class="button"><?= $selectedService === null ? 'Показать мастеров' : 'Показать свободное время' ?></button>
        </form>

        <?php if ($selectedService !== null && $eligibleMasters !== [] && $selectedBookingMasterId === null): ?>
            <p class="muted">Выберите мастера и нажмите «Показать свободное время».</p>
        <?php endif; ?>

        <?php if ($selectedBookingMasterId !== null && $selectedService !== null): ?>
            <h3>Свободное время мастера <?= h($selectedBookingMasterName ?? '') ?> на <?= h($bookingDate) ?></h3>
            <?php if ($bookingDate < date('Y-m-d')): ?>
                <p class="muted">Выберите сегодняшнюю или будущую дату.</p>
            <?php elseif ($availableSlots === []): ?>
                <p class="muted">На эту дату нет свободного времени по графику мастера.</p>
            <?php else: ?>
                <form method="post" class="form">
                    <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                    <input type="hidden" name="action" value="create_appointment">
                    <input type="hidden" name="return_page" value="booking">
                    <input type="hidden" name="service_id" value="<?= (int) $selectedServiceId ?>">
                    <input type="hidden" name="master_id" value="<?= (int) $selectedBookingMasterId ?>">
                    <input type="hidden" name="date" value="<?= h($bookingDate) ?>">
                    <label>Свободное время
                        <select name="time" required>
                            <?php foreach ($availableSlots as $slot): ?>
                                <option value="<?= h($slot) ?>"><?= h($slot) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <h3>Данные клиента</h3>
                    <label>ФИО клиента
                        <input type="text" name="client_name" maxlength="200" required>
                    </label>
                    <label>Телефон
                        <input type="text" name="client_phone" maxlength="40">
                    </label>
                    <label>Пол клиента
                        <select name="client_gender" required>
                            <option value="male" <?= $selectedService['for_gender'] === 'male' ? 'selected' : '' ?>>Мужской</option>
                            <option value="female" <?= $selectedService['for_gender'] === 'female' ? 'selected' : '' ?>>Женский</option>
                        </select>
                    </label>
                    <p class="muted">Продолжительность услуги: <?= (int) $selectedService['duration_min'] ?> мин. Стоимость: <?= number_format((float) $selectedService['price'], 2, '.', ' ') ?> руб.</p>
                    <div class="form-actions">
                        <button type="submit" class="button">Записать клиента</button>
                    </div>
                </form>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
</main>
</body>
</html>
