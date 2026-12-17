# Задачі фази 0 → станція 03 Збірка

Три лінії працюють паралельно, кожна у своєму git worktree і своїй гілці. Межі папок описані в [AGENTS.md](../AGENTS.md#хто-що-змінює).
Джерела правди: [intent v1.1](intent.md), [контракт 1.0](../contracts/README.md), [ADR 0001](adr/0001-passive-audit-only.md),
[ADR 0002](adr/0002-rest-contract.md).

| Лінія | Гілка | Worktree | Залежить від |
|---|---|---|---|
| checks | `lane/checks` | `../wpzero-checks` | тільки контракт |
| ui | `lane/ui` | `../wpzero-ui` | тільки контракт і фікстури |
| ci | `lane/ci` | `../wpzero-ci` | нічого; рев'ю PR інших ліній |

Порядок мерджу: `lane/ci` → `lane/checks` → `lane/ui`. Після мерджу всіх трьох іде станція 04
(ручний аудит реального сайту, DoD п. 8).

---

## lane/checks: перевірки і REST

**Папки:** `wp-zero-audit/includes/**` (крім `includes/admin/`), `tests/php/**`.
**Правило:** кожна задача починається з червоного PHPUnit-тесту. Мережа в тестах заборонена (`WP_HTTP_BLOCK_EXTERNAL`):
HTTP мокаємо через `pre_http_request`, DNS через обгортку, час і паузи через інжектований годинник.
HTML/заголовки для моків лежать у `tests/php/fixtures/`.

| ID | Задача | Вимоги |
|---|---|---|
| C1 | `Target`: нормалізація URL (схема за замовчуванням https), `host`, `dns_domain` (без `www.`, fallback на 2 останні мітки), відмова при userinfo, нестандартному порті, не-http(s). | B8, ADR 0002 |
| C2 | `Public_Ip_Guard`: хост резолвиться тільки в публічні IPv4/IPv6 (без loopback, private, link-local, reserved, multicast). Резолвер інжектується. | B8 |
| C3 | `Http_Client` поверх `wp_remote_get`: білий список шляхів, лічильник ≤ 20 з кожним редіректом, ручні редіректи (`redirection => 0`) з B8 на кожному кроці, UA `WP-Zero-Audit/0.1`, таймаут `min(5 с, залишок бюджету)`, пауза 250 мс, `limit_response_size` 2 МБ, бюджет 15 с. Відповіді кешуються в межах аудиту, щоб перевірки не робили повторних запитів. | B1–B4, B8, B9, ADR 0001 |
| C4 | `Dns_Resolver`: обгортка `dns_get_record` (TXT), лічильник ≤ 4, перевірка бюджету перед кожним запитом. | B3, B9 |
| C5 | Перевірки `https.*` (available, redirect, mixed_content). | R1 |
| C6 | Перевірки `headers.*` (hsts, content_type_options, frame_options, referrer_policy, server_disclosure). | R2 |
| C7 | Детекція WordPress (`is_wordpress`, `wordpress_signals`) тільки з уже завантажених відповідей; перевірки `wordpress.*` (version_disclosure з generator/readme/feed, user_enumeration з маскуванням `a***n`, xmlrpc за GET, jquery_version). Для не-WP усі `wordpress.*` отримують `skipped`. | R3, рішення 1, 2, 7 |
| C8 | Перевірки `email_dns.*` (spf, dmarc). | R4, рішення 6 |
| C9 | Перевірки `performance.*` локальні (html_weight, render_blocking_scripts, image_dimensions). | R5a |
| C10 | `Audit_Runner`: збирає звіт за `audit-result.schema.json` (`summary`, `pending_checks`, `requests`, таймінги). Недоступна ціль дає 200: `final_url: null`, `https.available` = fail, решта skipped. | ADR 0002 |
| C11 | REST `POST /wpzero/v1/audit` в `Plugin::register_rest_routes()`: `args` зі схеми запиту, `permission_callback` з `manage_options`, коди помилок з ADR 0002. Тест валідує відповідь за схемою через `opis/json-schema`. | B5, B6, DoD 3 |
| C12 | `Pagespeed_Client` і REST `POST /wpzero/v1/audit/pagespeed`: таймаут 25 с, 429/таймаут дають `skipped` з `metrics: null`, мапінг `metrics`, статус за score (≥ 90 pass, 50–89 warn, < 50 fail). Тест на `contracts/fixtures/sample-pagespeed*.json`. | R5b, B9 |
| C13 | Тести меж: ≤ 20 запитів, усі GET, UA і таймаут у кожному, редірект на `127.0.0.1` / `169.254.169.254` зупинено, повні логіни відсутні у відповіді, без `consent` немає жодного зовнішнього запиту. | DoD 5 |

**Перевірки лінії:** `npm run test:php`, PHPCS і `npm run validate:contracts`. До мерджу I1 PHPCS запускається так:
`npx wp-env run cli --env-cwd=wp-content/wpzero-repo vendor/bin/phpcs --standard=WordPress --extensions=php wp-zero-audit/wp-zero-audit.php wp-zero-audit/includes tests/php`;
після мерджу I1 зроби `git rebase main` і використовуй `npm run lint:php`.

**Готово, коли:** C1–C13 зроблені, перевірки лінії зелені, відповіді обох ендпоінтів валідні за схемами, контракт не змінено.

---

## lane/ui: адмінка на React

**Папки:** `wp-zero-audit/src/**` (Jest-тести поруч, у `__tests__/` або `*.test.js`).
**Правило:** розробка тільки на фікстурах з `contracts/fixtures/` (імпорт відносним шляхом); живий бекенд не потрібен.
Компоненти з `@wordpress/components`, запити через `@wordpress/api-fetch` (nonce він додає сам). Оболонку сторінки дає
`includes/admin/class-admin-page.php`: `window.wpZeroAudit = { restNamespace, rootId, version }`. Рядки через `__()`
з text domain `wp-zero-audit`. Дані з чужого сайту рендеряться тільки як текст (без `dangerouslySetInnerHTML`).

| ID | Задача | Вимоги |
|---|---|---|
| U1 | `api.js`: `runAudit({url, consent})`, `runPagespeed({url, consent})`; `report.js`: `summarise(checks)`, `mergePagespeed(report, pagespeedResult)`. Тест: злиття `sample-audit-response` + `sample-pagespeed-skipped` дорівнює `sample-result`. | ADR 0002 «Потік в UI» |
| U2 | `AuditForm`: поле URL, чекбокс «I own this site or have permission to audit it», кнопка **Run audit**, неактивна без чекбокса, з порожнім URL і під час запиту. | B5, сценарій 1 |
| U3 | `Report`: підсумок (pass/warn/fail/skipped), групи за категоріями, `CheckItem` (колір тільки за `status`, `severity` як мітка, evidence `items` і `sources` як текст, `recommendation`). Рендерить `sample-result.json`. | сценарій 2, контракт |
| U4 | Блок PageSpeed: стан «завантажується» для `pending_checks`, метрики (score, LCP, CLS, TBT, вага сторінки) з `sample-pagespeed.json`, стан `skipped` з `sample-pagespeed-skipped.json`. | DoD 6 |
| U5 | Помилки REST (400 `wpzero_*`, 401, 403) показуються через `Notice`; помилка `/audit/pagespeed` перетворюється на `skipped` у звіті. | ADR 0002 |
| U6 | `App`: форма → `/audit` → звіт → `/audit/pagespeed` → злиття. Jest з мокнутим `apiFetch`, перевіряє порядок викликів і стани. | сценарій 2 |

**Перевірки лінії:** `npm run test:js`, `npm run lint:js`, `npm run build`, `npm run validate:contracts`. Docker і wp-env не потрібні.

**Готово, коли:** U1–U6 зроблені, перевірки лінії зелені, контракт не змінено.

---

## lane/ci: CI, стиль, Playground, рев'ю

**Папки:** `.github/**`, `phpcs.xml.dist`, `blueprint.json`, `scripts/**`.

| ID | Задача | Вимоги |
|---|---|---|
| I1 | `phpcs.xml.dist`: WordPress Coding Standards, PHPCompatibilityWP `8.1-`, text domain `wp-zero-audit`, префікси `WPZeroAudit` / `wpzero`; шляхи `wp-zero-audit/`, `tests/php/`; виключити `build/`, `vendor/`, `node_modules/`. На поточному скелеті `npm run lint:php` має бути зеленим. Порушення в чужих файлах описати в PR, не правити. | DoD 7 |
| I2 | `.github/workflows/ci.yml` на `pull_request` і `push` у `main`. Джоби: **contracts** (`validate:contracts`), **js** (`lint:js`, `test:js`, `build`), **php** (`env:start`, `composer:install`, `test:php`, `lint:php`). Node 26 (як у `.nvmrc`; lock-файл згенеровано npm 11), кеш npm, мінімальні `permissions`. | DoD 7 |
| I3 | `scripts/check-boundaries.sh` і крок у CI: у `wp-zero-audit/` немає `wp_remote_post`, `wp_remote_request`, `wp_remote_head`, `curl_*`, `fsockopen`, `file_get_contents('http` поза класом `Http_Client`; немає `__return_true` у `permission_callback`. | ADR 0001 п. 6 |
| I4 | `blueprint.json` для WordPress Playground: PHP 8.1, логін, встановлення й активація плагіна з репозиторію, відкриття `wp-admin/admin.php?page=wp-zero-audit`. Описати в PR, як потрапляє `build/` (артефакт CI або zip). | демо для співбесіди |
| I5 | Рев'ю PR `lane/checks` і `lane/ui` за чеклистом: межі B1–B9, відповідність контракту, тест першим, секрети, escape/sanitize, межі папок. Висновок коментарем у PR. | процес |

**Перевірки лінії:** `npm run lint:php` (з новим `phpcs.xml.dist`), `npm run lint:js`, `npm run test:php`, `npm run test:js`,
`npm run validate:contracts`, `scripts/check-boundaries.sh`; workflow перевірено на PR (усі джоби зелені).

**Готово, коли:** I1–I4 змерджені першим PR, CI зелений на `main`, I5 виконано для кожного PR інших ліній.
