# Технічний борг

Свідомі компроміси прототипу. Кожен пункт: що зроблено, чому, як виправити, коли повернутися.

| # | Борг | Чому так | Як виправити | Звідки |
|---|---|---|---|---|
| TD1 | Мок `uuid` (`wp-zero-audit/src/__mocks__/uuid.js`) замість `transformIgnorePatterns` у `jest.config.cjs`. | `@wordpress/components` тягне ESM-only `uuid`, а Jest не трансформує `node_modules`. Мок лишився в папці лінії ui, спільний конфіг не чіпали. | Додати в `jest.config.cjs` `transformIgnorePatterns`, який пропускає `uuid` через `babel-jest`, і видалити мок. | PR #1 (lane/ui), рішення тимліда 2026-12-17 |
| TD2 | Кольори статусів в UI задані inline-стилями. | Окремий CSS треба підключати з PHP (`includes/admin/`), це не лінія ui. Для прототипу прийнятно. | Винести в `src/admin/style.scss`, збирати в `build/admin.css` (оболонка сторінки вже підключає його, якщо файл існує). | PR #1 (lane/ui), рішення тимліда 2026-12-17 |
| TD3 | Playground-демо (`blueprint.json`) ставить плагін з гілки `main` без `build/`: сторінка «Zero Audit» відкривається порожньою, без форми. | `build/` не комітимо в git; публікація zip як релізу потребує workflow з правом запису в репо. | Release-workflow, що на тег збирає zip з `build/` і публікує реліз; blueprint ставить плагін з URL цього zip. Тимчасово: завантажити zip-артефакт CI в Playground вручну. | PR #2 (lane/ci), рішення тимліда 2026-12-17 |
| TD4 | GitHub Actions на мажорних тегах (`@v5`), без Dependabot; у php-джобі немає кешу composer і Docker-образів. | Прототип: швидкість налаштування важливіша за supply-chain hardening і швидкість CI. | Закріпити actions на commit SHA, увімкнути Dependabot для `github-actions`, `npm`, `composer`; додати `actions/cache` для `vendor/` і кеш образів wp-env. | PR #2 (lane/ci), рішення тимліда 2026-12-17 |
