# WP Zero Audit

[![CI](https://github.com/xand0dev/wp-zero-audit/actions/workflows/ci.yml/badge.svg)](https://github.com/xand0dev/wp-zero-audit/actions/workflows/ci.yml)
![WordPress 6.x](https://img.shields.io/badge/WordPress-6.x-21759b)
![PHP 8.1+](https://img.shields.io/badge/PHP-8.1%2B-777bb4)
[![License: GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue)](LICENSE)

WordPress-плагін, який перевіряє чужий сайт ззовні, як анонімний відвідувач, і за кілька секунд дає звіт
з 18 перевірок: HTTPS, заголовки безпеки, WordPress, пошта (SPF, DMARC) і швидкість.
Кожен рядок звіту має статус `pass`, `warn`, `fail` або `skipped`, доказ і, якщо треба, рекомендацію.

Для кого: агенція, якій перед онбордингом клієнта треба швидко зрозуміти стан його сайту, коли доступу до адмінки
ще немає. Це первинний огляд, а не пентест.

**Кейс для показу:** [docs/CASE.md](docs/CASE.md) · **сайт з відео і хронологією:** [xand0dev.github.io/wp-zero-audit](https://xand0dev.github.io/wp-zero-audit/)

| Форма зі згодою | Звіт WordPress-сайту | Логін тільки маскою |
|---|---|---|
| ![Форма аудиту з чекбоксом дозволу](docs/screenshots/01-form.png) | ![Звіт: 8 pass, 5 warn, 4 fail, 1 skipped](docs/screenshots/03-report-wastesnake.jpg) | ![user_enumeration: fail, логін показано як a***n](docs/screenshots/04-user-enumeration-masked.jpg) |

Скриншоти з ручного аудиту 18.12.2026 на сайтах власника (станція 04), локальний wp-env.

## Запуск за 3 команди

Потрібні Node.js 26 (див. `.nvmrc`) і Docker. PHP і Composer на машині не потрібні: усе PHP-шне працює
в контейнерах [wp-env](https://www.npmjs.com/package/@wordpress/env).

```bash
npm ci
npm run build
npm run env:start
```

Адмінка: `http://localhost:<порт>/wp-admin` (порт пише в кінці виводу), логін `admin`, пароль `password` (тестові
дані wp-env), меню **Zero Audit**. Зупинити: `npm run env:stop`.

## Межі безпеки

Форма, що робить запити на довільний URL, легко стає інструментом атаки. Тому межі записані в
[intent](docs/intent.md) (B1–B9) до першого рядка коду, зібрані в одному HTTP-клієнті й перевіряються тестами та
скриптом `scripts/check-boundaries.sh` у CI.

- **Тільки GET** до фіксованого списку шляхів: головна, `robots.txt`, `sitemap.xml`, `/wp-json/`, `/xmlrpc.php`,
  `readme.html`, `/feed/`. Жодних POST, логінів, перебору паролів чи сканування портів.
- **Не більше 20 запитів** до сайту на аудит, кожен крок редіректу рахується. Пауза 250 мс, таймаути,
  чесний User-Agent `WP-Zero-Audit/0.1`.
- **Захист від SSRF:** адреса має бути публічною, IP перевіряється на кожному редіректі. `localhost`, приватні мережі
  й `169.254.169.254` відхиляються.
- **Згода обов'язкова** і перевіряється на сервері в обох ендпоінтах.
- **REST тільки для адміністраторів:** `permission_callback` з `manage_options`, nonce, sanitize на вході,
  escape на виході.
- **Ліміт часу:** основний аудит вкладається в 15 с, PageSpeed має окремий запит з таймаутом 25 с.

## Зміст

- [Запуск за 3 команди](#запуск-за-3-команди)
- [Межі безпеки](#межі-безпеки)
- [Як користуватися](#як-користуватися)
- [Що перевіряє](#що-перевіряє)
- [Як влаштовано](#як-влаштовано)
- [Розробка і тести](#розробка-і-тести)
- [Як це зроблено](#як-це-зроблено)
- [Обмеження](#обмеження)
- [Документи](#документи)

## Як користуватися

1. Встанови й активуй плагін. В адмінці з'явиться пункт меню **Zero Audit** (потрібне право `manage_options`).
2. Введи адресу сайту, наприклад `https://example.com`. Перевіряється головна сторінка і стандартні шляхи
   WordPress; шлях з адреси відкидається.
3. Постав галочку «Я власник сайту або маю дозвіл на аудит». Без неї кнопка неактивна, а сервер відхилить запит.
4. Натисни **Run audit**. Основний звіт приходить за кілька секунд, результат PageSpeed для мобільних
   доповнюється окремим запитом.

## Що перевіряє

| Категорія | Перевірка | Що дивимось |
|---|---|---|
| HTTPS | `https.available` | головна відкривається по HTTPS з валідним сертифікатом |
| | `https.redirect` | `http://` постійним редіректом (301/308) веде на `https://` |
| | `https.mixed_content` | на HTTPS-сторінці немає ресурсів по `http://` |
| Заголовки | `headers.hsts` | є `Strict-Transport-Security` з `max-age` не менше 180 днів |
| | `headers.content_type_options` | `X-Content-Type-Options: nosniff` |
| | `headers.frame_options` | захист від вбудовування у фрейм: `X-Frame-Options` або CSP `frame-ancestors` |
| | `headers.referrer_policy` | заданий `Referrer-Policy` |
| | `headers.server_disclosure` | `Server` і `X-Powered-By` не показують версій ПЗ |
| WordPress | `wordpress.version_disclosure` | версія WordPress не видна в `<meta name="generator">`, `/feed/` чи `readme.html` |
| | `wordpress.user_enumeration` | `/wp-json/wp/v2/users` не віддає список користувачів (у звіті логіни тільки маскою `a***n`) |
| | `wordpress.xmlrpc` | `/xmlrpc.php` закритий |
| | `wordpress.jquery_version` | jQuery не старший за 3.5.0 |
| Пошта | `email_dns.spf` | у домену рівно один SPF-запис |
| | `email_dns.dmarc` | є DMARC-запис з політикою `quarantine` або `reject` |
| Швидкість | `performance.html_weight` | HTML головної до 200 КБ |
| | `performance.render_blocking_scripts` | скрипти в `<head>` мають `defer` або `async` |
| | `performance.image_dimensions` | картинки мають `width` і `height` |
| | `performance.pagespeed_mobile` | оцінка PageSpeed Insights для мобільних, LCP, CLS, TBT, вага сторінки |

Якщо сайт не на WordPress, перевірки WordPress отримують `skipped`. Точні пороги з назвами констант лежать
у [contracts/README.md](contracts/README.md#пороги-перевірок).

## Як влаштовано

```mermaid
flowchart LR
    UI["Адмінка<br/>React"] -->|"POST /wpzero/v1/audit"| REST["Rest_Controller<br/>права, nonce, згода, URL"]
    REST --> RUN["Audit_Runner<br/>бюджет 15 с"]
    RUN --> CHK["Перевірки<br/>HTTPS, заголовки, WordPress,<br/>пошта, швидкість"]
    CHK --> HTTP["Http_Client<br/>білий список, ≤ 20 запитів,<br/>публічний IP на кожному кроці"]
    CHK --> DNS["Dns_Resolver<br/>≤ 4 запити"]
    UI -->|"POST /wpzero/v1/audit/pagespeed"| PSI["Pagespeed_Client<br/>таймаут 25 с"]
```

Відповіді обох ендпоінтів описані JSON Schema в [contracts/](contracts/README.md). Адмінка спершу показує
основний звіт, потім додає в нього результат PageSpeed і перераховує підсумок. Чому ендпоінтів два, пояснює
[ADR 0002](docs/adr/0002-rest-contract.md).

```
wp-zero-audit/            плагін
  includes/               REST, HTTP-клієнт, DNS, перевірки (checks/)
  src/admin/              адмінка на React
tests/php/                PHPUnit, мережа замокана
contracts/                JSON Schema і приклади відповідей
docs/                     intent, ADR, задачі, технічний борг
scripts/                  перевірка контракту і меж безпеки
```

## Розробка і тести

```bash
npm run composer:install   # PHP-залежності для тестів і PHPCS (у контейнері)
```

| Що | Команда |
|---|---|
| PHPUnit | `npm run test:php` |
| PHPCS (WordPress Coding Standards) | `npm run lint:php` |
| Jest | `npm run test:js` |
| ESLint | `npm run lint:js` |
| Контракт | `npm run validate:contracts` |
| Адмінка в режимі розробки | `npm start` |

Тести не ходять в інтернет: HTTP мокається через `pre_http_request`, DNS через обгортку. CI на кожен PR запускає
PHPUnit, PHPCS, Jest, ESLint, збірку, перевірку контракту і скрипт меж безпеки.

## Як це зроблено

Прототип зібрано за один вечір командою AI-агентів, якою керував тимлід: від першого коміту до останнього мерджу
71 хвилина (21:49 → 23:00 за git), специфікацію готували до першого коміту.

1. Спершу intent з межами безпеки, JSON-контракт і два ADR, затверджені тимлідом.
2. Три агенти Claude Code працювали паралельно, кожен у своєму git worktree і тільки у своїх папках
   (`lane/checks`, `lane/ui`, `lane/ci`; правила в [AGENTS.md](AGENTS.md)). Тест першим.
3. PR #1–#3 пройшли рев'ю Codex у read-only пісочниці, PR #2–#4 пройшли CI (PR #1 змерджено до появи
   workflow, його код відтоді покриває CI на `main`). Мерджив тільки тимлід.
4. Наприкінці ручний аудит живого тестового сайту з дозволом власника.

Результат: 219 тестів PHPUnit, 34 тести Jest, PHPCS без зауважень, зелений CI.

## Обмеження

- **Не пентест.** Вразливі плагіни, слабкі паролі й відкриті бекапи плагін свідомо не шукає
  ([ADR 0001](docs/adr/0001-passive-audit-only.md)).
- **PageSpeed без API-ключа** часто відповідає 429. Тоді перевірка отримує `skipped`.
- **WordPress Playground:** `blueprint.json` ставить плагін з гілки `main`, де немає зібраної адмінки (`build/` не в
  git), тому сторінка там порожня. Для повного демо завантаж у Playground zip-артефакт з останнього зеленого прогону CI.
  Release-workflow заплановано (TD3).
- Решта відомих обмежень (DNS rebinding, сайти тільки з IPv6 та інші) у [журналі технічного боргу](docs/tech-debt.md).

## Документи

| Документ | Про що |
|---|---|
| [docs/CASE.md](docs/CASE.md) | кейс: процес, цифри, рішення, що знайшло рев'ю |
| [docs/intent.md](docs/intent.md) | мета, межі безпеки B1–B9, критерії приймання |
| [contracts/README.md](contracts/README.md) | JSON-контракт звіту і REST, пороги перевірок |
| [docs/adr/](docs/adr/) | архітектурні рішення |
| [docs/tasks.md](docs/tasks.md) | задачі трьох ліній |
| [docs/tech-debt.md](docs/tech-debt.md) | технічний борг |
| [AGENTS.md](AGENTS.md) | правила для AI-агентів |

## Ліцензія

[GPL-2.0-or-later](LICENSE), як і WordPress.
