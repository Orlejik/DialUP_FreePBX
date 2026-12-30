# История изменений

## Snapshot 2026-12-29 / упаковка 2026-12-30

Исходная версия module.xml: 16.0.1. Это дата snapshot, не новый номер версии модуля.

| Этап | Изменение | Статус |
|---|---|---|
| Предшествующая версия | Multi-queue, ACL, UI Monitoring/Operators/Settings, jobs/import history, worker pool, admission, priority/parallel controls, FTP per queue and encrypted credentials, recovery | Сохранено из актуальной выгрузки |
| 1288–1299 | AMI SIPshowpeer, динамический IP, порт, OK и регистрация; SIP guard при выборе и перед резервированием | Установлено; AMI tests PASS |
| 1300–1303 | Terminal tracker V07 и Listener V08; ручное восстановление call 42 через completion API | Установлено; call 42 закрыт |
| 1306–1337 | Индексированные CDR/CEL запросы, agent_no_answer evidence, locked guard, atomic V03, Recovery Executor V05; cron read-only | Тесты исторических кейсов пройдены |
| 1343–1355 | SIP recheck после резервирования; атомарное cancel до Originate; no attempts increment | Установлено; mock и temporary MariaDB tests PASS; integration disconnect/timeout PASS |
| 1363–1368 | Atomic recovery на MariaDB 5.5 temporary tables, duplicate prevention, terminal time safety, fresh AMI, rollback injection, gate activation и cron execute | Hardened V05 установлен, cron подтверждён 28.12.2026 |
| 1369–1374 | 1С CDR accountcode=1C, userfield=1C_EVENT_ID только клиентский leg -b; без изменения schema CDR | Установлено и подтверждено на новых звонках |
| Packaging | Отделены активные файлы, schema-only, templates, инструкции; добавлены precheck/install/upgrade/rollback/verify | Новый Git-ready пакет; стендовый deploy не проведён |

Тесты, перечисленные для ранних этапов, основаны на предоставленных пользователем серверных выводах. Их не следует считать повторно выполненными при упаковке.

## Ограничения / дальнейшее развитие

- Отдельная фактическая длительность разговора с оператором для CDR/1C пока не реализована; billsec клиентского leg не равен ей гарантированно.
- Не включены экспериментальные GSM/priority версии, не входящие в active dependency closure; дальнейшие разработки сохранять отдельными ветками.
- При отключении MicroSIP между последним SIP check и подключением клиентской стороны остаётся временное окно; terminal tracker и Recovery защищают от зависших статусов, не гарантируют ответ оператора.
- Поддержка PJSIP, новые версии платформы и полноценные clean-install/upgrade/rollback тесты требуют отдельной проверки.
