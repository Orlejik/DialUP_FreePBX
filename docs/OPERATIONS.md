# Эксплуатация и интеграция 1С

## Сервисы

```bash
systemctl status dialup-scheduler.service dialup-listener.service
systemctl status dialup-live-channels.timer
journalctl -u dialup-listener.service -n 100 --no-pager
tail -n 100 /var/log/dialup-scheduler.log
tail -n 100 /var/log/dialup-worker-pool.log
tail -n 100 /var/log/dialup-recovery.log
tail -n 100 /var/log/dialup/importer-v03.log
tail -n 100 /var/log/dialup/recovery-v03.log
```

Scheduler и Listener независимы по назначению: scheduler инициирует, listener наблюдает события. Выключение группы не останавливает процесс Scheduler. Остановка scheduler через systemctl stop использует graceful helper; не применять kill -9. Это остановка всей автоматической диспетчеризации, не отдельного текущего звонка. Гейт-файлы независимо управляют фоновым recovery и importer.

## Проверки без вызова

```bash
php scripts/ami-probe.php 115 452
asterisk -rx 'sip show peer 452'
asterisk -rx 'queue show 115'
php /opt/dialup/engine_v04_work.php --dry-run
php /opt/dialup/recovery_v05_1366/post_originate_executor_v05.php --dry-run
mysql -t asterisk -e "SELECT id,job_id,extension,status,updated_at FROM dialup_calls WHERE status IN ('reserved','originating','ringing','client_answered','agent_connected');"
```

Номера — примеры из процесса тестирования, замените на нужные. Тесты с Originate выполняйте только по согласованному сценарию. Recovery cron работает раз в 5 минут, только gate разрешает записи. No candidate в логе является нормой. Для конкретного зависшего вызова проверьте AMI канал, call_id, linkedid, terminal CEL и pending completion. Не завершать ошибочно живой вызов и не менять counters вручную.

## CDR-контракт 1С

База asteriskcdrdb, таблица cdr. Штатные поля: accountcode varchar(20), userfield varchar(255), uniqueid varchar(32). Для Dial Up:

- accountcode: 1C;
- userfield: 1C_ + исходное значение Event ID (строка, включая все подчёркивания и ведущие нули);
- uniqueid: dialup-N-b — клиентская сторона, N — dialup_calls.id;
- linkedid: dialup-N-a — корреляция обеих сторон.
- calldate, src, dst, disposition, duration, billsec — штатные поля CDR.

Пример: 1C_DU_GR_601_00000000000004955036. Оригинальные ручные события 1С с 1C_CRC64_... не являются Dial Up.

### Выборка для 1С

Используйте ограничение периода. На большой production БД перед длительной выборкой проверьте EXPLAIN (индексы accountcode, calldate, uniqueid; linkedid в CDR не индексирован в экспортированной системе). Не ищите по OR или LIKE без ограничений.

```sql
SELECT calldate, src, dst, accountcode, userfield,
       duration, billsec, disposition, uniqueid
FROM asteriskcdrdb.cdr
WHERE accountcode='1C'
  AND calldate >= '2026-12-28 00:00:00'
  AND calldate < '2026-12-29 00:00:00'
  AND uniqueid LIKE 'dialup-%-b'
ORDER BY calldate DESC
LIMIT 100;
```

Для одного конкретного звонка фильтруйте точным indexed uniqueid, например WHERE uniqueid='dialup-55-b'. Для CEL используйте точный linkedid='dialup-55-a'. Один event может быть набран несколько раз, поэтому попытки следует отличать по uniqueid, а клиента/событие — userfield. Не считать все ANSWERED реально обслуженными оператором. Факт соединения можно проверять в собственных данных Dial Up:

```sql
SELECT c.id, j.event_id, c.status, c.result,
       c.answered_at, c.connected_at, c.ended_at
FROM asterisk.dialup_calls c
JOIN asterisk.dialup_jobs j ON j.id=c.job_id
WHERE c.id=55;
```

connected_at не NULL — зафиксировано соединение по логике Listener. Для будущей аналитики точного разговора нужно согласовать bridge-based измерение и отдельное поле или набор данных. Разница ended_at-connected_at лишь приблизительный показатель, особенно при восстановлении. Полнота CDR зависит от штатных настроек backend; отсутствие записи не заменяется синтетической CDR.

## Backup, секреты и эксплуатационная безопасность

Резервируйте /opt/dialup, модуль FreePBX, /etc/dialup, оба dialplan файла, три cron, unit и drop-in, sudoers/helpers, и таблицы dialup_*; отдельно CDR/CEL по политике компании. Хранить FTP key вместе с резервной БД, но только в защищённом хранилище. Отсутствующий ключ означает невозможность расшифровать ранее сохранённые источники. Не храните конфигурацию с секретами в Git.

Регулярно проверяйте logrotate и диск: логи scheduler, recovery и worker растут. Доступ к CDR и событиям — только по назначению и с минимально достаточными правами. FTP credentials и AMI secrets не печатать в diagnostics. Не ослаблять контроль подписи модулей/ACL глобально.
