# Технічний борг

Свідомі компроміси прототипу. Кожен пункт: що зроблено, чому, як виправити, коли повернутися.

| # | Борг | Чому так | Як виправити | Звідки |
|---|---|---|---|---|
| TD1 | Мок `uuid` (`wp-zero-audit/src/__mocks__/uuid.js`) замість `transformIgnorePatterns` у `jest.config.cjs`. | `@wordpress/components` тягне ESM-only `uuid`, а Jest не трансформує `node_modules`. Мок лишився в папці лінії ui, спільний конфіг не чіпали. | Додати в `jest.config.cjs` `transformIgnorePatterns`, який пропускає `uuid` через `babel-jest`, і видалити мок. | PR #1 (lane/ui), рішення тимліда 2026-12-17 |
| TD2 | Кольори статусів в UI задані inline-стилями. | Окремий CSS треба підключати з PHP (`includes/admin/`), це не лінія ui. Для прототипу прийнятно. | Винести в `src/admin/style.scss`, збирати в `build/admin.css` (оболонка сторінки вже підключає його, якщо файл існує). | PR #1 (lane/ui), рішення тимліда 2026-12-17 |
