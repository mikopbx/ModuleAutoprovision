<?php

declare(strict_types=1);
/*
 * CLI regression runner для Lib/Phonebook/GrandstreamPhonebook.
 * Без внешних зависимостей. Запуск из корня модуля:
 *
 *   php tests/GrandstreamPhonebookTest.php
 *
 * Формат сверяется с Grandstream XML Phonebook Guide: корень AddressBook,
 * группы pbgroup, у контакта минимум одно из FirstName/LastName, Phone с
 * type/phonenumber/accountindex и Group.
 */

use Modules\ModuleAutoprovision\Lib\Phonebook\GrandstreamPhonebook;

const CLASS_FILE = __DIR__ . '/../Lib/Phonebook/GrandstreamPhonebook.php';
const SCRUB_CLASS_FILE = __DIR__ . '/../Lib/Phonebook/YealinkPhonebook.php';

/** @var array<int, array{0: string, 1: callable}> $tests */
$tests = [];

function test(string $name, callable $fn): void
{
    global $tests;
    $tests[] = [$name, $fn];
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function strictXml(string $body): SimpleXMLElement
{
    $previous = libxml_use_internal_errors(true);
    try {
        libxml_clear_errors();
        $xml = simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NONET);
        $errors = libxml_get_errors();
        check($xml !== false && $errors === [], 'Ответ должен быть полным корректным XML');
        return $xml;
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
}

/**
 * Рендер не должен выдавать PHP-предупреждения (они попали бы в тело ответа).
 */
function assertNoPhpWarnings(callable $fn): void
{
    set_error_handler(
        static function (int $no, string $str): bool {
            throw new RuntimeException("PHP warning: $str");
        }
    );
    try {
        $fn();
    } finally {
        restore_error_handler();
    }
}

function loadClass(): void
{
    static $loaded = false;
    if ($loaded) {
        return;
    }
    check(is_file(CLASS_FILE), 'Отсутствует ' . CLASS_FILE);
    check(is_file(SCRUB_CLASS_FILE), 'Отсутствует ' . SCRUB_CLASS_FILE);
    require SCRUB_CLASS_FILE;
    require CLASS_FILE;
    $loaded = true;
}

function contact(string $name, string $number, string $groupId = ''): array
{
    return ['name' => $name, 'number' => $number, 'group_id' => $groupId];
}

// ---------------------------------------------------------------------------
// A. Структура документа по гайду Grandstream
// ---------------------------------------------------------------------------

test(
    'A1: корень AddressBook, version, pbgroup и полный Contact',
    static function (): void {
        loadClass();
        $xml = GrandstreamPhonebook::render(
            [['id' => '2', 'name' => 'Sales']],
            [contact('Иванов Иван', '1001', '2')]
        );
        check(str_starts_with($xml, '<?xml version="1.0" encoding="UTF-8"?>'), 'Документ начинается с декларации UTF-8');
        $root = strictXml($xml);
        check($root->getName() === 'AddressBook', 'Корень должен быть AddressBook');
        check((string)$root->version === '1', 'version=1 как в официальном примере');
        check(count($root->pbgroup) === 1, 'Одна группа');
        check((string)$root->pbgroup[0]->id === '2', 'pbgroup/id');
        check((string)$root->pbgroup[0]->name === 'Sales', 'pbgroup/name');
        check(count($root->Contact) === 1, 'Один контакт');
        $c = $root->Contact[0];
        check((string)$c->FirstName === 'Иван', 'FirstName — имя');
        check((string)$c->LastName === 'Иванов', 'LastName — фамилия');
        check(count($c->Phone) === 1, 'Один Phone');
        check((string)$c->Phone[0]['type'] === 'Work', 'Phone/@type=Work');
        check((string)$c->Phone[0]->phonenumber === '1001', 'Phone/phonenumber');
        check((string)$c->Phone[0]->accountindex === '0', 'Phone/accountindex=0');
        check((string)$c->Group === '2', 'Group содержит идентификатор группы');
    }
);

test(
    'A2: контакт без группы не содержит элемент Group',
    static function (): void {
        loadClass();
        $xml = GrandstreamPhonebook::render([], [contact('Пётр', '1002')]);
        $root = strictXml($xml);
        check(count($root->pbgroup) === 0, 'Групп нет — pbgroup не пишется');
        check(count($root->Contact[0]->Group) === 0, 'Group отсутствует у контакта без группы');
    }
);

test(
    'A3: пустая книга — валидный документ AddressBook c version',
    static function (): void {
        loadClass();
        $xml = GrandstreamPhonebook::render([], []);
        $root = strictXml($xml);
        check($root->getName() === 'AddressBook', 'Корень AddressBook');
        check((string)$root->version === '1', 'version присутствует');
        check(count($root->Contact) === 0, 'Контактов нет');
    }
);

// ---------------------------------------------------------------------------
// B. Разделение имени из Users.username
// ---------------------------------------------------------------------------

test(
    'B1: splitName — «Фамилия Имя», одиночное слово, лишние пробелы',
    static function (): void {
        loadClass();
        check(GrandstreamPhonebook::splitName('Иванов Иван') === ['Иванов', 'Иван'], 'Первое слово — фамилия');
        check(GrandstreamPhonebook::splitName('Иванов  Иван ') === ['Иванов', 'Иван'], 'Лишние пробелы отбрасываются');
        check(GrandstreamPhonebook::splitName('Иванов Иван Петрович') === ['Иванов', 'Иван Петрович'], 'Остаток — имя целиком');
        check(GrandstreamPhonebook::splitName('Пётр') === ['', 'Пётр'], 'Слово без пробела — имя');
        check(GrandstreamPhonebook::splitName('   ') === ['', ''], 'Пустая строка');
    }
);

test(
    'B2: только имя — без LastName; у контакта всегда есть хотя бы одно из имён',
    static function (): void {
        loadClass();
        $root = strictXml(GrandstreamPhonebook::render([], [contact('Пётр', '1002')]));
        check((string)$root->Contact[0]->FirstName === 'Пётр', 'FirstName из одиночного слова');
        check(count($root->Contact[0]->LastName) === 0, 'LastName отсутствует');
    }
);

test(
    'B3: пустое имя — FirstName дополняется номером',
    static function (): void {
        loadClass();
        $root = strictXml(GrandstreamPhonebook::render([], [contact('', '1003')]));
        $c = $root->Contact[0];
        $hasName = ((string)$c->FirstName !== '') || ((string)$c->LastName !== '');
        check($hasName, 'Хотя бы одно из имён должно присутствовать');
        check((string)$c->FirstName === '1003', 'FirstName — номер как fallback');
    }
);

// ---------------------------------------------------------------------------
// C. Устойчивость к данным: экранирование, санитизация, дубликаты
// ---------------------------------------------------------------------------

test(
    'C1: XML-метасимволы в имени, группе и номере не ломают документ',
    static function (): void {
        loadClass();
        $trickyName = 'Фамилия & <tag> "x" \'y\'';
        $xml = GrandstreamPhonebook::render(
            [['id' => '1', 'name' => 'Отдел & <Support>']],
            [contact($trickyName, '10&01', '1')]
        );
        $root = strictXml($xml);
        check((string)$root->pbgroup[0]->name === 'Отдел & <Support>', 'Название группы round-trip');
        check((string)$root->Contact[0]->LastName === 'Фамилия', 'Фамилия round-trip');
        check((string)$root->Contact[0]->FirstName === '& <tag> "x" \'y\'', 'Имя round-trip');
        check((string)$root->Contact[0]->Phone[0]->phonenumber === '10&01', 'Номер round-trip');
        check(!str_contains($xml, '<Support>'), 'Сырой текст не должен попадать как разметка');
    }
);

test(
    'C2: санитизация — управляющие символы и битый UTF-8, emoji сохраняется',
    static function (): void {
        loadClass();
        assertNoPhpWarnings(
            static function () use (&$xml): void {
                $xml = GrandstreamPhonebook::render(
                    [['id' => '1', "name" => "Bad\x01\x02Ctrl"]],
                    [
                        contact("A\xC3(B", "9\x001"),
                        contact("Emoji 😀 Таб\tстрока", '9002'),
                    ]
                );
            }
        );
        $root = strictXml($xml);
        check((string)$root->pbgroup[0]->name === 'BadCtrl', 'Управляющие символы в группе удалены');
        check((string)$root->Contact[0]->FirstName === "A\u{FFFD}(B", 'Битый UTF-8 заменён U+FFFD');
        check((string)$root->Contact[0]->Phone[0]->phonenumber === '91', 'U+0000 в номере удалён');
        check((string)$root->Contact[1]->LastName === 'Emoji', 'Фамилия с unicode сохранена');
        check((string)$root->Contact[1]->FirstName === "😀 Таб\tстрока", 'Emoji и табуляция в имени сохранены');
    }
);

test(
    'C3: id контактов сквозные и уникальные при повторе имени сотрудника',
    static function (): void {
        loadClass();
        $xml = GrandstreamPhonebook::render(
            [],
            [contact('Иванов Иван', '1001'), contact('Иванов Иван', '1002'), contact('Петров Пётр', '1003')]
        );
        $root = strictXml($xml);
        check(count($root->Contact) === 3, 'Все контакты на месте');
        check((string)$root->Contact[0]->id === '1', 'id первого контакта');
        check((string)$root->Contact[1]->id === '2', 'id второго контакта');
        check((string)$root->Contact[2]->id === '3', 'id третьего контакта');
    }
);

test(
    'C4: числовые идентификаторы групп остаются данными, а не тегами',
    static function (): void {
        loadClass();
        $xml = GrandstreamPhonebook::render(
            [['id' => '123', 'name' => '123 Group'], ['id' => '7', 'name' => 'Отдел 7']],
            [contact('Иванов Иван', '1001', '123')]
        );
        $root = strictXml($xml);
        check(count($root->pbgroup) === 2, 'Обе группы записаны');
        check((string)$root->pbgroup[0]->id === '123', 'Числовой id группы — содержимое элемента');
        check((string)$root->Contact[0]->Group === '123', 'Ссылка на группу сохранена');
    }
);

test(
    'C5: рендер не печатает предупреждения PHP в тело ответа',
    static function (): void {
        loadClass();
        assertNoPhpWarnings(
            static function () use (&$xml): void {
                $xml = GrandstreamPhonebook::render(
                    [['id' => '1', 'name' => "Weird \xB1\x31 group"]],
                    [contact("\xF0\x28\x8C\x28", '9001')]
                );
            }
        );
        check(!str_contains($xml, 'Warning') && !str_contains($xml, 'Deprecated'), 'Тело не должно содержать текст предупреждений');
        strictXml($xml);
    }
);

// ---------------------------------------------------------------------------
// Runner
// ---------------------------------------------------------------------------

$passed = 0;
$failed = 0;
foreach ($tests as [$name, $fn]) {
    try {
        $fn();
        $passed++;
        echo "ok   - $name\n";
    } catch (Throwable $e) {
        $failed++;
        echo "FAIL - $name\n      {$e->getMessage()}\n";
    }
}

echo "\nПроверок: " . count($tests) . ", прошло: $passed, упало: $failed\n";
exit($failed === 0 ? 0 : 1);
