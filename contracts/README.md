# Контракт WP Zero Audit

**Версія 1.0, затверджено тимлідом 2026-12-17.** Зміни тільки окремим PR у `contracts/` і тільки з «ок» тимліда
(див. [ADR 0002](../docs/adr/0002-rest-contract.md), розділ «Версіонування»).

| Файл | Що описує |
|---|---|
| `audit-request.schema.json` | Тіло `POST /wpzero/v1/audit` і `POST /wpzero/v1/audit/pagespeed`: `{ url, consent: true }`. |
| `audit-result.schema.json` | Відповідь `POST /wpzero/v1/audit`; та сама форма у злитого повного звіту. `$defs.check` спільний для обох відповідей. |
| `pagespeed-result.schema.json` | Відповідь `POST /wpzero/v1/audit/pagespeed`: рівно одна перевірка `performance.pagespeed_mobile` з `metrics`. |

Правила перевірки (`$defs.check`):

- обов'язкові поля: `id, category, title, status, severity, evidence, recommendation`;
- `status` визначає колір у UI; `severity` описує важливість перевірки, а не результат;
- `recommendation`: непорожній рядок при `warn`/`fail`, `null` при `pass`/`skipped`;
- `metrics` є тільки в `performance.pagespeed_mobile` (`null`, якщо перевірку пропущено).

| Фікстура | Що показує |
|---|---|
| `fixtures/sample-result.json` | Повний злитий звіт: 18 перевірок, 5 категорій, усі 4 статуси. |
| `fixtures/sample-audit-response.json` | Відповідь `/audit`: PageSpeed у `pending_checks`. |
| `fixtures/sample-pagespeed.json` | Успішна відповідь `/audit/pagespeed`: score 58, LCP, CLS, TBT, вага сторінки. |
| `fixtures/sample-pagespeed-skipped.json` | `/audit/pagespeed` при 429: `skipped`, `metrics: null`. |

## Пороги перевірок

Пороги затверджено тимлідом (рішення по PR #3, п. 5). Константи лежать у `wp-zero-audit/includes/`; таблиця описує
поведінку і має змінюватися разом із ними.

| Перевірка | Константа | Поріг | Статус |
|---|---|---|---|
| `https.available` | `Https_Checks::HOME_ERROR_STATUS` | HTTPS-головна відповіла зі статусом ≥ 400 | `warn` |
| `https.redirect` | `Https_Checks::PERMANENT_REDIRECTS` | у ланцюжку http→https є крок не 301/308 | `warn` |
| `headers.hsts` | `Header_Checks::HSTS_MIN_MAX_AGE` | `max-age` < 15552000 с (180 днів); заголовка немає → `fail` | `warn` |
| `headers.server_disclosure` | `Header_Checks::PHP_MIN_SUPPORTED` | `X-Powered-By: PHP/x.y` < 8.2: до рекомендації додається примітка про EOL (статус не змінює) | — |
| `wordpress.xmlrpc` | `WordPress_Checks::XMLRPC_BLOCKED_STATUSES` | 401, 403, 404, 410 без тексту XML-RPC → «заблоковано» | `pass` |
| `wordpress.xmlrpc`, `wordpress.user_enumeration` | `WordPress_Checks::INCONCLUSIVE_STATUSES` | будь-який 5xx, 408, 429 без потрібних даних; справжній вміст (текст XML-RPC → `warn`, JSON-список користувачів → `fail`) має пріоритет | `skipped` |
| `wordpress.jquery_version` | `WordPress_Checks::JQUERY_FAIL_BELOW` | версія < 3.0.0, `severity: high` | `fail` |
| `wordpress.jquery_version` | `WordPress_Checks::JQUERY_WARN_BELOW` | версія < 3.5.0 (CVE-2020-11022/11023) | `warn` |
| `performance.html_weight` | `Performance_Checks::HTML_WARN_BYTES` | HTML > 204800 байт (200 КБ) | `warn` |
| `performance.html_weight` | `Performance_Checks::HTML_FAIL_BYTES` | HTML > 1048576 байт (1024 КБ) | `fail` |
| `performance.html_weight` | `Http_Client::MAX_RESPONSE_BYTES` | відповідь обрізано на 2097152 байт (2 МБ) | `fail` |
| `performance.pagespeed_mobile` | `Pagespeed_Client::SCORE_PASS_MIN` | score ≥ 90 | `pass` |
| `performance.pagespeed_mobile` | `Pagespeed_Client::SCORE_WARN_MIN` | 50 ≤ score < 90; score < 50 → `fail` | `warn` |

Перевірка: `npm run validate:contracts` (ajv, draft 2020-12, strict). Окрім схем перевіряє, що
`sample-audit-response` + `sample-pagespeed-skipped` після злиття дорівнюють `sample-result`.
