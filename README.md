# WP Zero Audit

[![CI](https://github.com/xand0dev/wp-zero-audit/actions/workflows/ci.yml/badge.svg)](https://github.com/xand0dev/wp-zero-audit/actions/workflows/ci.yml)

WordPress-плагін для агенцій: вводиш URL публічного сайту, ставиш «маю дозвіл на аудит», натискаєш **Run audit**
і отримуєш звіт `pass / warn / fail / skipped` з доказами й рекомендаціями. Аудит тільки пасивний: GET-запити
до публічних сторінок, DNS і PageSpeed Insights API ([ADR 0001](docs/adr/0001-passive-audit-only.md)).
Це первинний огляд, а не пентест.

**Кейс з відео і хронологією:** [xand0dev.github.io/wp-zero-audit](https://xand0dev.github.io/wp-zero-audit/)

## Що перевіряє

| Категорія | Перевірки |
|---|---|
| HTTPS | сертифікат, редірект з http на https, змішаний контент |
| Заголовки | HSTS, X-Content-Type-Options, захист від фреймів, Referrer-Policy, витік версій сервера |
| WordPress | видима версія, відкритий список користувачів (логіни маскуються), xmlrpc, версія jQuery |
| Пошта | SPF, DMARC |
| Швидкість | вага HTML, скрипти, що блокують рендер, картинки без розмірів, PageSpeed для мобільних |

Межі безпеки (B1–B9 в [intent](docs/intent.md)): тільки GET до білого списку шляхів, не більше 20 запитів на аудит,
перевірка публічного IP на кожному редіректі, обов'язкова згода, доступ тільки з `manage_options`.

## Як це зроблено

Прототип зібрано за один вечір (≈ 1 год 20 хв за історією git) командою AI-агентів, якою керував тимлід:

- спершу intent з межами безпеки, JSON-контракт і ADR, затверджені тимлідом;
- три агенти Claude Code паралельно, кожен у своєму git worktree і тільки у своїх папках
  (`lane/checks`, `lane/ui`, `lane/ci`, правила в [AGENTS.md](AGENTS.md)), тест першим;
- кожен PR проходив CI і рев'ю Codex у read-only пісочниці, мерджив тільки тимлід;
- наприкінці ручний аудит живого тестового сайту з дозволом власника.

Результат: 219 тестів PHPUnit без мережі, 34 тести Jest, PHPCS з WordPress Coding Standards, зелений CI.

## Запуск

Потрібні Node.js 26 (див. `.nvmrc`) і Docker (PHP і Composer на машині не потрібні).

```bash
npm ci
npm run env:start          # WordPress + плагін, адмінка: http://localhost:<порт>/wp-admin (admin / password)
npm run composer:install   # PHP-залежності для тестів і PHPCS
npm run build
```

## Перевірки якості

```bash
npm run test:php
npm run test:js
npm run validate:contracts
```

## Демо в WordPress Playground

`blueprint.json` відкриває Playground з активованим плагіном і сторінкою «Zero Audit». Обмеження прототипу: плагін
ставиться з гілки `main` без зібраної адмінки (`build/` не в git), тому сторінка порожня. Для повного демо завантаж
у Playground zip-артефакт з останнього зеленого прогону CI. Release-workflow заплановано, див.
[docs/tech-debt.md](docs/tech-debt.md) (TD3).

## Документи

- [Intent](docs/intent.md): мета, межі безпеки, критерії приймання
- [Контракт](contracts/README.md): JSON Schema звіту і REST
- [ADR](docs/adr/): архітектурні рішення
- [Задачі ліній](docs/tasks.md)
- [Технічний борг](docs/tech-debt.md)

## Ліцензія

GPL-2.0-or-later, як і WordPress.
