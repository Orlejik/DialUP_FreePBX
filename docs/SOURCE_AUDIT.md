# Аудит источника и ограничения

Источник: dialup_export_20261229-175556.7z, дата выгрузки 29.12.2026 17:55:56 EET. Из рабочей части экспорта выбраны активные entry points и рекурсивные literal require/include/exec зависимости. Полный приватный архив PRIVATE-BACKUP не извлекался и не включён. Из более старого архива файлы поверх актуальных не подмешивались.

- 63 файла runtime/UI (включая module.xml) из активного dependency closure, сохранены относительные версии и имена. Единственное изменение UI: реальный пример номера в placeholder ручного задания заменён нейтральным 0XXXXXXXX.
- Версии с суффиксом staged оставлены там, где именно они используются в production.
- 26 таблиц / 196 столбцов. SQL schema-only адаптирован для чистой установки: DROP TABLE и значения AUTO_INCREMENT removed, добавлена строка безопасной dispatch configuration. Существующая БД не мигрируется.
- 2 диалплан-фрагмента, 4 эффективных unit/timer, 3 cron. Listener drop-in сведён к эффективному ExecStart; старые production drop-ins на обновлении сохраняются. Scheduler ExecStop добавлен в базовый unit.
- Два /usr/local/sbin helper не были представлены в source. Реализованы новые минимальные варианты; sudoers template — новый, не копия production. При upgrade существующие helpers сохраняются.
- AMI template содержит placeholder, ключ FTP генерируется на сервере; пароль FTP вводится в UI. В архив не включены AMI ini, ключи, gate-файлы, записи клиентов, полный FreePBX config, root backup, logs или CDR/CEL data.
- Проверка возможных приватных IP/прямых присвоений secret/password выполнена по исходникам по шаблонам, не является гарантией отсутствия всех секретов. Перед push необходимо дополнительное review/secret scan. 

## Что проверено при упаковке

Проверка целостности и структуры ZIP, сравнение исходных PHP/UI файлов с экспортом (один обезличенный placeholder), проверка literal dependencies, bash -n для shell scripts, отсутствие DROP в fresh schema, наличие ожидаемых CDR/SIP/Recovery интеграций, checksum manifest. Полноценной FreePBX/MariaDB/Asterisk среды здесь нет; PHP CLI отсутствует в среде упаковки. PHP syntax проверки выполняет precheck.sh на целевом сервере, а производственный исходный код ранее проходил серверные проверки. Не утверждаем, что новый installer, helper scripts, module registration или rollback уже прошли end-to-end тест.

## Результат

Git-ready пакет пригоден для ревью и импорта в репозиторий. Для production installation сначала необходима приёмка на стенде согласно INSTALL.md. Это исходники и инструкция восстановления, не полная резервная копия рабочей системы.
