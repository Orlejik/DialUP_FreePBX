# Архитектура Dial Up 2.0

Состояние рабочего кода: 29.12.2026. Среда: FreePBX 16 / Asterisk 16.30.0 / PHP 7.4 / MariaDB 5.5.65.

## Поток данных

```text
1C → FTP CSV → Importer V03 → dialup_jobs (pending)
                                   ↓
FreePBX UI → настройки / ACL → Scheduler → Dispatch Router
                                   ↓
                     Worker(s) + QueueStatus + ExtensionState
                                   ↓
                     SIPshowpeer → reservation → SIP recheck
                                   ↓
                     AMI Originate → Local/...@from-internal/n
                         client leg ;2 (dialup-ID-b)
                         agent leg  ;1 (dialup-ID-a)
                                   ↓
              from-promo-agent → SIP/operator → UserEvent
                                   ↓
                    AMI Listener V08 → completion → wrapup
                                   ↓
              Recovery cron if needed + CDR metadata → 1C
```

### Импорт

Importer V03 (importer_v03_guarded_v07.php, FTP CSV pipeline V05) запускается раз в минуту. FTP источник и период настроены по очереди; защищённая URI хранится в БД с AES-256-GCM и привязкой к queue ID. Ключ 32 байта на сервере, вне Git. Старая V02 и новая V03 не должны работать одновременно. Валидный файл сегодняшней даты проходит проверки размера, mtime, имени и содержимого. Импорт транзакционный; source_file и журнал импорта позволяют обрабатывать повторные файлы. Удаление FTP — только после подтверждённой записи и повторной проверки; quarantine/delete/recovery контролируют ошибки. FTP, не SFTP, — формат URI, реально реализованный в текущем исходнике.

### Scheduler и распределение

scheduler_v01.sh держит flock, каждые 10 секунд очищает истёкший wrapup и запускает dispatch_router_v01.sh. Router выбирает legacy либо worker_pool_v01.sh; активная реализация — engine_v04_work.php, admission guard сериализует проверку лимитов. Учитываются настройки включения очереди, расписание, дата задания, remaining attempts, retry, enabled operators и лимиты одновременных вызовов. Включение Parallel не включает саму очередь. Для корректности под высокой нагрузкой не изменяйте лимиты без проверки.

### SIP и резервирование

Проверяются enabled operator, QueueMember Status=1, InCall=0, Paused=0 и ExtensionState Status=0. SIPshowpeer дополнительно требует корректного динамического SIP peer, IP, ненулевого порта, статуса OK и регистрации. Ошибка AMI блокирует отправку. Guard используется при выборе и повторно перед резервированием; после reserve и prepare выполняется ещё одна проверка перед mark dispatch. Если оператор стал недоступен, pre_originate_cancel_v01.php в транзакции проверяет токен и состояние, закрывает служебную запись, возвращает job в pending и освобождает оператора. Счётчики попыток не увеличиваются, Originate не выполняется. Воркеры могут перейти к другому доступному оператору только при безопасном отказе до отправки. SIP-статус не гарантирует, что телефон не отключится в следующий момент, поэтому нужен recovery.

### Lifecycle и Listener

Статусы jobs: pending, reserved, calling, completed, failed, cancelled.
Статусы calls: reserved, originating, ringing, client_answered, agent_connected, ended, failed.
Отдельный dialup_operator_state содержит reserved/calling/wrapup (отсутствие строки — нет активной reservation). Attempts увеличиваются при принятии Originate в существующем lifecycle. Listener V08 с terminal tracker V07 отслеживает AMI события и завершение каналов; UserEvent DialUpClientConnected возникает на операторской стороне при ответе SIP и используется для корреляции. Pending completion обрабатывает гонки между событием и записью об Originate. linkedid и уникальные IDs dialup-ID-a/b не менять.

### Recovery

Recovery Runner каждые 5 минут под flock. Stale executor V03 восстанавливает безопасные pre-dispatch состояния. Отдельный Post-Originate V05 (recovery_v05_1366) рассматривает старые client_answered без connected_at, проверяет полный CDR/CEL след, terminal time, отсутствие активных каналов и повторно проверяет DB state под блокировками. Возраст кандидата не менее 180 сек; интервал расписания 5 минут не гарантирует фиксированный срок освобождения. Неоднозначный случай требует ручного review. Вся запись результата agent_no_answer, изменение call/job/operator и pending completion выполняются атомарно. Повторное восстановление блокируется. Gate root-owned с содержимым ENABLED и закрытыми правами; при отсутствии только dry-run. Recovery не создаёт звонки.

### CDR для 1С

AMI передаёт наследуемую переменную __DIALUP_CDR_USERFIELD=1C_ + event ID. Уникальный канал клиента dialup-ID-b получает CHANNEL(accountcode)=1C и CDR(userfield) до внешнего Dial в predial hook. Операторская запись dialup-ID-a специально не маркируется. Существующие правила обычных вызовов 1C_CRC64 не включены в пакет и не заменяются. CDR ANSWERED и billsec отражают клиентскую сторону, не гарантируют разговор с оператором. Для подтверждения подключения используйте dialup_calls.connected_at и result; точная длительность разговора отдельно не реализована.

## Карта компонентов

| Компонент | Путь после установки |
|---|---|
| Scheduler / Router / Workers | /opt/dialup/scheduler_v01.sh, dispatch_router_v01.sh, worker_pool_v01.sh |
| Engine | /opt/dialup/engine_v04_work.php |
| AMI, SIP | /opt/dialup/ami_client.php, sip_availability_guard_v01.php, live_test.php |
| Reservation | /opt/dialup/reservation.php, pre_originate_cancel_v01.php, call_lifecycle.php |
| Listener | /opt/dialup/ami_listener_v08_terminal_staged.php |
| Tracker | /opt/dialup/channel_tracker_v07_terminal_staged.php |
| Recovery | /opt/dialup/recovery_runner_v01.sh и recovery_v05_1366/ |
| FTP | /opt/dialup/importer_v03_guarded_v07.php, ftp_csv_pipeline_v05.php |
| UI | /var/www/html/admin/modules/dialup/page.dialup.php |
| Runtime config | /etc/dialup/ami.ini, queue_source.key, gates |
| Monitoring | /run/dialup-*-status.json, heartbeat, live-channels snapshot |

## База данных и безопасность

26 таблиц в asterisk; структурная схема в database/schema.sql. Основные: jobs, calls, operator_state, group_settings, managed_queues, dispatch_settings, queue_dispatch_settings, pending_completions, queue source/import/recovery, ACL и audit. История вызовов хранится вне репозитория. Все таблицы InnoDB. Схема не содержит CDR/CEL и бизнес-данных; в asteriskcdrdb уже должны существовать штатные таблицы Asterisk. Для CDR recovery применяются точные indexed lookup по uniqueid; CEL по linkedid; не сканировать всю крупную таблицу.

Доступ UI проверяется FreePBX и локальными permissions; включать администраторские операции только авторизованным сотрудникам. Секреты AMI/FTP не коммитить. PHP-код общается с FreePBX DB; доступ к /etc/freepbx.conf должен соответствовать штатной конфигурации. FTP не шифрует транспорт сам по себе: используйте защищённый внутренний сегмент.
