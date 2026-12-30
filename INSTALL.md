# Установка и обновление Dial Up 2.0

## 1. Требования и ограничения

Поддерживаемая конфигурация из выгрузки: FreePBX 16, Asterisk 16.30.0 с chan_sip (не PJSIP), PHP 7.4 CLI и веб, MariaDB 5.5.65, Linux/systemd, cron. Требуются PDO MySQL, openssl, ftp, posix, mbstring; утилиты mysql, asterisk, fwconsole, flock, timeout, sudo/visudo. Команды выполняются root на тестовом сервере до развёртывания в Production. Доступ mysql root должен работать через локальную конфигурацию, без пароля в командной строке. Локальная база FreePBX называется asterisk, CDR/CEL — asteriskcdrdb. Нужны действующая исходящая маршрутизация, очередь и зарегистрированный SIP-оператор. Никакой автоматической установки FreePBX, Asterisk или MariaDB.

**Внимание:** данный Git-ready установщик создан при упаковке, не является прежним серверным скриптом; полноценный стендовый прогон ещё не проведён. Не запускайте его первым делом на рабочем FreePBX.

## 2. Новая установка

1. Сделайте резервную копию FreePBX, БД и конфигурации. Создайте рабочую директорию, распакуйте именно файлы репозитория (не в /).
2. Выполните команды:

```bash
sha256sum -c MANIFEST.sha256
sudo bash scripts/install.sh --fresh
sudo bash scripts/install.sh --fresh --apply
```

Первый вызов проверяет совместимость, все PHP-файлы через php -l и план слияния диалплана. Второй требует отсутствия таблиц dialup_*, активных Dial Up сервисов и cron. Создаёт только собственные таблицы, одну безопасную строку dispatch settings (parallel=0, лимиты=1), файлы и шаблон AMI. DDL MariaDB не откатывается транзакцией целиком. Повторный --fresh при наличии таблиц блокируется. В случае частичной установки не удаляйте таблицы самостоятельно; проверьте резервную копию и схему.

3. В существующем FreePBX AMI настройте отдельную локальную учётную запись с минимально нужными правами для Login, QueueStatus, ExtensionState, SIPshowpeer, CoreShowChannels, Originate и событий call; доступ только с разрешённых адресов. Не используйте общий AMI admin. Примените настройки AMI штатными средствами FreePBX. Создайте конфигурацию:
```bash
install -m 0640 -o root -g asterisk /etc/dialup/ami.ini.example /etc/dialup/ami.ini
vi /etc/dialup/ami.ini
php scripts/ami-probe.php
# Для конкретной очереди и SIP-номера:
php scripts/ami-probe.php 115 452
```
Примеры номеров замените на стендовые. AMI probe только читает состояние, не инициирует звонки. Ключ FTP генерируется локально, 32 байта, root:asterisk 0640; сделайте защищённую резервную копию ключа вместе с базой.

4. Зарегистрируйте локальный модуль через Module Admin или штатный CLI:
```bash
fwconsole ma install dialup
```
Проверьте статус и подпись модуля в Module Admin. Пакет содержит исходный module.xml, не включает сертификат подписи, не отключает проверки подписи. Если политика FreePBX блокирует локальный модуль, согласуйте его публикацию/подписание с администратором.

5. Установщик добавляет только две Dial Up секции в extensions_custom.conf и hook в extensions_override_freepbx.conf, если они отсутствуют. Если найдено другое содержание одноимённого контекста, он остановится; объедините вручную, сохранив сторонние правила. Проверьте, что FreePBX загружает override до default и макрос dialout-trunk вызывает predial-hook. Примените диалплан:
```bash
asterisk -rx 'dialplan reload'
asterisk -rx 'dialplan show from-promo-agent'
asterisk -rx 'dialplan show macro-dialout-trunk-predial-hook'
```
Обычные вызовы 1C_CRC64 не должны измениться. Маршрут с префиксом 992 сохранён в исходном коде; настройте его на стенде при необходимости, не копируя чужие транки.

6. Включите только Listener и мониторинг:
```bash
systemctl enable --now dialup-listener.service dialup-live-channels.timer
bash scripts/verify.sh
```
Создайте управляемую очередь через Add Queue, назначьте операторов и права. Оставьте Dial Up Group Status OFF. Проверьте SIP availability и импорт dry run на тестовой очереди. Для FTP настройте источник через интерфейс и оставьте Delete after Retrieving выключенным до проверки.

7. После согласования установите cron:
```bash
bash scripts/activate-cron.sh --apply
```
Сами активационные файлы не создаются. Для чистой установки автоматические записи Recovery и FTP включаются отдельным решением администратора:
```bash
# Включить только нужную функцию после тестов.
# FTP V03: файл V02 должен отсутствовать.
printf 'ENABLED\n' | install -m 0644 -o root -g root /dev/stdin /etc/dialup/enable-importer-v03
printf 'ENABLED\n' | install -m 0600 -o root -g root /dev/stdin /etc/dialup/enable-stale-recovery
printf 'ENABLED\n' | install -m 0600 -o root -g root /dev/stdin /etc/dialup/enable-post-originate-recovery
```
Настройка cron восстановления — 5 минут, импорт — 1 минута. Отключение функции: убрать соответствующий gate (при необходимости сохранить резервную копию), не отключать весь Asterisk.

8. Когда тестовый оператор готов, включите Scheduler и только одну подготовленную очередь:
```bash
# Только если scheduler не запущен и предыдущая остановка полностью завершена:
rm -f /run/dialup-scheduler.stop
systemctl start dialup-scheduler.service
```
Включать автозапуск при загрузке (`systemctl enable dialup-scheduler.service`) — отдельное решение. Убедитесь, что звонки тестовые, оператор принимает вызовы и CDR заполнен.

## 3. Обновление существующей установки

Сделайте архив кода, конфигурации, ключа FTP и логический резервный дамп таблиц Dial Up. Сохраните отдельно состояние gates, systemd overrides, sudoers и cron. **Не загружайте эти backup в Git.**

1. Выключите управляемые очереди через UI и дождитесь завершения звонков. Остановите Scheduler штатно, затем Listener и timer. Не останавливайте Asterisk.
2. Перенесите три cron-файла Dial Up за пределы /etc/cron.d в приватную резервную папку (не редактируйте остальные задания); проверьте также crontab и нестандартные задания. Дождитесь завершения запущенных процессов. Не продолжайте при незавершённых звонках.
3. Выполните `bash scripts/upgrade.sh`, затем `bash scripts/upgrade.sh --apply`. Проверяются 26 таблиц и типы обязательных столбцов, InnoDB и наличие ключа/AMI. Схема не применяется, никакой DROP/UPDATE бизнес-данных не выполняется. Сторонние и старые файлы в /opt/dialup не удаляются; существующие вспомогательные скрипты и drop-ins systemd сохранены. При отличии DB contract нужен отдельный migration.
4. Сравните эффективные unit-файлы `systemctl cat dialup-listener.service dialup-scheduler.service`; прежний drop-in может переопределить новый unit. Проверьте sudoers и права, dialplan, выполните reload, AMI probe и verify.
5. Верните сохранённые cron-файлы либо поставьте новые через activate-cron.sh, если ранее не изменялись; не создавайте дубли. Возобновите Listener/timer, Scheduler и очереди по одному после проверок. Gate-файлы при обновлении не изменяются, поэтому cron может сразу выполнять разрешённые операции.

## 4. Rollback

При установке создаётся /root/dialup-git-backup.XXXXXXXX, запишите точный путь. После остановки всех Dial Up процессов и cron:
```bash
bash scripts/rollback.sh /root/dialup-git-backup.XXXXXXXX
```
Скрипт проверяет, что файлы после установки не изменились; при drift или частичной установке блокируется и требуется ручное восстановление из backup. Возвращаются файлы, не БД, ключи, gates, cron или прежние состояния сервисов. В свежей установке созданная схема остаётся. После rollback проверяйте диалплан, module registration, sudoers и service overrides вручную. DB rollback отдельно по резервной копии и только с одобрением DBA.

## 5. Приёмка

- UI доступен, авторизация по очередям корректна; Scheduler/Listener отображаются правильно.
- SIP зарегистрирован, статус OK; отключённый оператор блокируется до Originate; попытки не увеличиваются (тест на контролируемом стенде).
- Проверить успешный клиентский звонок, отсутствие зависших reservation, wrapup и CDR correlation.
- Проверить FTP с тестовым файлом и отключённым удалением, повторный импорт, затем контролируемое удаление.
- Recovery dry-run, далее безопасный контрольный сценарий восстановления на стенде и логи cron. Не создавать искусственно зависшую запись в Production.
- Не считать установщик проверенным на чистом FreePBX до фактического выполнения всех этих пунктов.
