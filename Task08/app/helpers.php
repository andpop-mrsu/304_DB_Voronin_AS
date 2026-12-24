<?php

declare(strict_types=1);

function h(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirectTo(string $query = ''): void
{
    header('Location: index.php' . $query);
    exit;
}

function setFlash(string $type, string $message): void
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function getFlash(): ?array
{
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return is_array($flash) ? $flash : null;
}

function postString(string $name): string
{
    return trim((string) ($_POST[$name] ?? ''));
}

function validDate(string $date): bool
{
    $parsed = DateTime::createFromFormat('!Y-m-d', $date);
    return $parsed !== false && $parsed->format('Y-m-d') === $date;
}

function getAvailableSlots(PDO $pdo, int $masterId, string $date, int $serviceDuration): array
{
    if (!validDate($date) || $serviceDuration <= 0) {
        return [];
    }

    $weekday = (int) (new DateTime($date))->format('N');
    $scheduleStmt = $pdo->prepare(
        'SELECT start_time, end_time
         FROM schedule
         WHERE master_id = :master_id AND weekday = :weekday
         ORDER BY start_time'
    );
    $scheduleStmt->execute([
        ':master_id' => $masterId,
        ':weekday' => $weekday,
    ]);
    $workIntervals = $scheduleStmt->fetchAll();

    if ($workIntervals === []) {
        return [];
    }

    $busyStmt = $pdo->prepare(
        "SELECT
            a.appointment_datetime,
            COALESCE(SUM(s.duration_min), 0) AS duration_min
         FROM appointments a
         LEFT JOIN appointment_services aps ON aps.appointment_id = a.id
         LEFT JOIN services s ON s.id = aps.service_id
         WHERE a.master_id = :master_id
           AND date(a.appointment_datetime) = :work_date
           AND a.status IN ('scheduled', 'completed')
         GROUP BY a.id, a.appointment_datetime"
    );
    $busyStmt->execute([
        ':master_id' => $masterId,
        ':work_date' => $date,
    ]);

    $busyIntervals = [];
    foreach ($busyStmt->fetchAll() as $busy) {
        $busyStart = (int) (new DateTime($busy['appointment_datetime']))->format('H') * 60
            + (int) (new DateTime($busy['appointment_datetime']))->format('i');
        $busyIntervals[] = [
            'start' => $busyStart,
            'end' => $busyStart + max(0, (int) $busy['duration_min']),
        ];
    }

    $slots = [];
    $isToday = $date === date('Y-m-d');
    $currentMinutes = (int) date('H') * 60 + (int) date('i');
    foreach ($workIntervals as $interval) {
        [$startHour, $startMinute] = array_map('intval', explode(':', substr($interval['start_time'], 0, 5)));
        [$endHour, $endMinute] = array_map('intval', explode(':', substr($interval['end_time'], 0, 5)));
        $workStart = $startHour * 60 + $startMinute;
        $workEnd = $endHour * 60 + $endMinute;

        for ($candidate = $workStart; $candidate + $serviceDuration <= $workEnd; $candidate += 15) {
            if ($isToday && $candidate <= $currentMinutes) {
                continue;
            }
            $candidateEnd = $candidate + $serviceDuration;
            $isFree = true;

            foreach ($busyIntervals as $busy) {
                if ($candidate < $busy['end'] && $busy['start'] < $candidateEnd) {
                    $isFree = false;
                    break;
                }
            }

            if ($isFree) {
                $slots[] = sprintf('%02d:%02d', intdiv($candidate, 60), $candidate % 60);
            }
        }
    }

    return array_values(array_unique($slots));
}

function getEligibleMasters(PDO $pdo, int $serviceId): array
{
    $stmt = $pdo->prepare(
        "SELECT m.id, m.full_name
         FROM masters m
         JOIN services s ON s.id = :service_id
         WHERE m.is_active = 1
           AND m.fire_date IS NULL
           AND (
                s.for_gender = 'both'
                OR m.specialization = 'universal'
                OR m.specialization = s.for_gender
           )
         ORDER BY m.full_name"
    );
    $stmt->execute([':service_id' => $serviceId]);
    return $stmt->fetchAll();
}

function validateMasterData(array $input): array
{
    $name = trim((string) ($input['full_name'] ?? ''));
    $phone = trim((string) ($input['phone'] ?? ''));
    $specialization = (string) ($input['specialization'] ?? '');
    $salaryPercent = filter_var($input['salary_percent'] ?? null, FILTER_VALIDATE_FLOAT);

    if ($name === '') {
        throw new InvalidArgumentException('Укажите ФИО мастера.');
    }
    if (!in_array($specialization, ['male', 'female', 'universal'], true)) {
        throw new InvalidArgumentException('Выберите корректную специализацию.');
    }
    if ($salaryPercent === false || $salaryPercent <= 0 || $salaryPercent > 100) {
        throw new InvalidArgumentException('Процент зарплаты должен быть от 0 до 100.');
    }

    return [$name, $phone !== '' ? $phone : null, $specialization, (float) $salaryPercent];
}

function validTime(string $time): bool
{
    return preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time) === 1;
}
