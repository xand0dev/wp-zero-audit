# WP Zero Audit

WordPress-плагін для агенцій: вводиш URL публічного сайту, ставиш «маю дозвіл на аудит», натискаєш **Run audit**
і отримуєш звіт `pass / warn / fail / skipped` з доказами й рекомендаціями. Аудит тільки пасивний: GET-запити
до публічних сторінок, DNS і PageSpeed Insights API ([ADR 0001](docs/adr/0001-passive-audit-only.md)).
Це первинний огляд, а не пентест.

> Статус: фаза 0, скелет. Перевірки й UI розробляються в лініях, див. [docs/tasks.md](docs/tasks.md).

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

## Документи

- [Intent](docs/intent.md): мета, межі безпеки, критерії приймання
- [Контракт](contracts/README.md): JSON Schema звіту і REST
- [ADR](docs/adr/): архітектурні рішення
- [Задачі ліній](docs/tasks.md)
