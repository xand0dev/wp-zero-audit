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

Перевірка: `npm run validate:contracts` (ajv, draft 2020-12, strict). Окрім схем перевіряє, що
`sample-audit-response` + `sample-pagespeed-skipped` після злиття дорівнюють `sample-result`.
