<?php

declare(strict_types=1);

// StateStore не имеет внешних зависимостей, поэтому тест работает и без vendor/autoload
if (file_exists(__DIR__ . '/../vendor/autoload.php')) {
    require __DIR__ . '/../vendor/autoload.php';
} else {
    require __DIR__ . '/../src/Storage/StateStore.php';
}

use App\Storage\StateStore;

echo "🧪 Запуск тестов StateStore (streak-логика пропавших тредов)...\n\n";

$tmpDb = sys_get_temp_dir() . '/state_store_test_' . bin2hex(random_bytes(4)) . '.sqlite';

$cleanup = function () use ($tmpDb): void {
    if (file_exists($tmpDb)) {
        @unlink($tmpDb);
    }
};
register_shutdown_function($cleanup);

// Test 1: Первый пропущенный день — streak = 1, алерта нет
$store = new StateStore($tmpDb);
$streak = $store->recordMissing('twg', '2026-12-01');
assert($streak === 1, "Первый день отсутствия должен давать streak = 1, получено {$streak}");
assert($store->shouldAlert('twg', 3) === false, "Алерт не должен срабатывать на 1-й день");
echo "1. Первый пропущенный день (streak = 1, без алерта)... OK!\n";

// Test 2: Следующие подряд дни — streak растет, алерт ровно на 3-й день
$streak = $store->recordMissing('twg', '2026-12-02');
assert($streak === 2, "Второй день подряд должен давать streak = 2, получено {$streak}");
assert($store->shouldAlert('twg', 3) === false, "Алерт не должен срабатывать на 2-й день");

$streak = $store->recordMissing('twg', '2026-12-03');
assert($streak === 3, "Третий день подряд должен давать streak = 3, получено {$streak}");
assert($store->shouldAlert('twg', 3) === true, "Алерт должен срабатывать на 3-й день подряд");
echo "2. Три дня подряд (алерт на 3-й день)... OK!\n";

// Test 3: Повторный запуск не спамит алертом в том же эпизоде
$store->markAlerted('twg', '2026-12-03');
$streak = $store->recordMissing('twg', '2026-12-04');
assert($streak === 4, "Четвертый день подряд должен давать streak = 4, получено {$streak}");
assert($store->shouldAlert('twg', 3) === false, "Алерт не должен повторяться в том же эпизоде");
echo "3. Без повторного алерта в том же эпизоде... OK!\n";

// Test 4: Тред найден — streak сбрасывается
$store->recordFound('twg');
assert($store->getStreak('twg') === 0, "После находки треда streak должен быть 0");
assert($store->shouldAlert('twg', 3) === false, "После находки треда алерт не должен срабатывать");
echo "4. Сброс после находки треда... OK!\n";

// Test 5: Пропуск дня (gap) сбрасывает streak заново с 1
$store->recordMissing('utwg', '2026-12-01');
$store->recordMissing('utwg', '2026-12-02');
$store->recordMissing('utwg', '2026-12-03');
$streak = $store->recordMissing('utwg', '2026-12-06'); // пропуск 2 дней
assert($streak === 1, "После пропуска дней streak должен начинаться с 1, получено {$streak}");
assert($store->shouldAlert('utwg', 3) === false, "После сброса алерт не должен срабатывать");
echo "5. Сброс streak при пропуске дней... OK!\n";

// Test 6: Новый эпизод (после сброса) снова вызывает алерт на 3-й день
$store->markAlerted('utwg', '2026-12-01'); // «старый» алерт из прошлого эпизода
$store->recordMissing('utwg', '2026-12-07');
$store->recordMissing('utwg', '2026-12-08');
assert($store->shouldAlert('utwg', 3) === false, "На 2-й день нового эпизода алерта быть не должно");
$store->recordMissing('utwg', '2026-12-09');
assert($store->shouldAlert('utwg', 3) === true, "В новом эпизоде алерт должен сработать на 3-й день");
echo "6. Новый эпизод снова вызывает алерт... OK!\n";

// Test 7: Повторная запись за ту же дату идемпотентна
$store->recordFound('utwg');
$store->recordMissing('twg', '2026-12-10');
$streak = $store->recordMissing('twg', '2026-12-10');
assert($streak === 1, "Повторная запись за ту же дату не должна увеличивать streak, получено {$streak}");
echo "7. Идемпотентность за ту же дату... OK!\n";

echo "\n🎉 Все тесты StateStore пройдены!\n";
