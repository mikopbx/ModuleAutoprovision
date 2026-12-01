<?php

declare(strict_types=1);
/*
 * Copyright © MIKO LLC - All Rights Reserved
 * Unauthorized copying of this file, via any medium is strictly prohibited
 * Proprietary and confidential
 */

namespace Modules\ModuleAutoprovision\Lib\Phonebook;

use XMLWriter;

/**
 * Сериализация телефонной книги Grandstream без зависимостей от Phalcon и БД.
 *
 * Формат — официальный XML Phonebook (Grandstream XML Phonebook Guide):
 * корень AddressBook, группы pbgroup/{id,name}, контакты Contact с FirstName
 * и LastName (минимум одно из них обязательно), Phone/@type + phonenumber +
 * accountindex и Group с идентификатором группы. Если в настройке телефона
 * указан путь без имени файла, аппарат сам запрашивает <путь>/phonebook.xml.
 *
 * MikoPBX хранит имя одной строкой (Users.username), обычно «Фамилия Имя»,
 * поэтому при экспорте строка разбивается эвристикой splitName(). XML
 * собирается через XMLWriter + YealinkPhonebook::scrub(), как и книга
 * Yealink: спецсимволы и повреждённые данные не ломают документ.
 */
final class GrandstreamPhonebook
{
    /**
     * @param array<int, array> $groups   [['id' => ..., 'name' => ...], ...]
     * @param array<int, array> $contacts [['name' => ..., 'number' => ..., 'group_id' => ...], ...]
     */
    public static function render(array $groups, array $contacts): string
    {
        $writer = new XMLWriter();
        $writer->openMemory();
        $writer->setIndent(true);
        $writer->setIndentString("\t");
        $writer->startDocument('1.0', 'UTF-8');

        $writer->startElement('AddressBook');
        $writer->writeElement('version', '1');
        foreach ($groups as $group) {
            $writer->startElement('pbgroup');
            $writer->writeElement('id', (string)($group['id'] ?? ''));
            $writer->writeElement('name', YealinkPhonebook::scrub((string)($group['name'] ?? '')));
            $writer->endElement();
        }
        $contactId = 0;
        foreach ($contacts as $contact) {
            $contactId++;
            $number = YealinkPhonebook::scrub((string)($contact['number'] ?? ''));
            [$lastName, $firstName] = self::splitName((string)($contact['name'] ?? ''));
            if ($lastName === '' && $firstName === '') {
                // По гайду у контакта должно быть хотя бы одно из имён.
                $firstName = $number;
            }
            $writer->startElement('Contact');
            // Идентификатор сквозной по всей книге: у сотрудника с несколькими
            // SIP-номерами user_id продублировал бы его.
            $writer->writeElement('id', (string)$contactId);
            if ($firstName !== '') {
                $writer->writeElement('FirstName', YealinkPhonebook::scrub($firstName));
            }
            if ($lastName !== '') {
                $writer->writeElement('LastName', YealinkPhonebook::scrub($lastName));
            }
            $writer->startElement('Phone');
            $writer->writeAttribute('type', 'Work');
            $writer->writeElement('phonenumber', $number);
            $writer->writeElement('accountindex', '0');
            $writer->endElement();
            $groupId = (string)($contact['group_id'] ?? '');
            if ($groupId !== '') {
                $writer->writeElement('Group', $groupId);
            }
            $writer->endElement();
        }
        $writer->endElement();
        $writer->endDocument();

        return $writer->flush();
    }

    /**
     * Разбивает имя из Users.username на [фамилию, имя]: первое слово
     * считается фамилией, остаток — именем; строка без пробела целиком
     * становится именем.
     *
     * @return array{string, string}
     */
    public static function splitName(string $username): array
    {
        $username = trim($username);
        $spacePos = strpos($username, ' ');
        if ($spacePos === false) {
            return ['', $username];
        }

        return [substr($username, 0, $spacePos), trim(substr($username, $spacePos + 1))];
    }
}
