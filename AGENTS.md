# AGENTS.md: WP Zero Audit

WordPress-плагін: пасивний аудит публічного сайту (HTTPS, заголовки, WordPress, SPF/DMARC, швидкодія) зі звітом
`pass / warn / fail / skipped`. Перед роботою прочитай:
[docs/intent.md](docs/intent.md) (мета, межі B1–B9, DoD), [contracts/README.md](contracts/README.md) (контракт 1.0),
[docs/adr/](docs/adr/) і свою лінію в [docs/tasks.md](docs/tasks.md).

## Стек

WordPress 6.x, PHP 8.1+, без фреймворків і page builders. HTTP до цілі тільки через `wp_remote_get`.
Адмінка: React (`@wordpress/scripts`, `@wordpress/components`, `@wordpress/api-fetch`), REST `wpzero/v1`.
Тести: PHPUnit (WordPress test suite у wp-env, окремі таблиці `wptests_*`), Jest 30 + Testing Library
(`@wordpress/scripts` 38 за замовчуванням тягне Vitest, тому використовуємо `test-unit-jest` і `jest.config.cjs`). Стиль: PHPCS + WordPress Coding Standards. CI: GitHub Actions.
На машині немає PHP і Composer: усе PHP-шне запускається у wp-env (Docker).

## Команди

| Що | Команда |
|---|---|
| Встановити JS-залежності | `npm ci` |
| Підняти WordPress (порт пише в кінці виводу) | `npm run env:start` |
| Зупинити / скинути БД | `npm run env:stop` / `npm run env:reset` |
| PHP-залежності (у контейнері) | `npm run composer:install` |
| PHPUnit | `npm run test:php` (аргументи після `--`, напр. `npm run test:php -- --filter Https`) |
| PHPCS | `npm run lint:php` (працює після задачі I1 від lane/ci; до того тимчасова команда з docs/tasks.md) |
| Jest | `npm run test:js` |
| ESLint | `npm run lint:js` |
| Збірка адмінки | `npm run build` (dev: `npm start`) |
| Перевірка контракту | `npm run validate:contracts` |
| WP-CLI | `npx wp-env run cli wp plugin list` |

Адмінка: `http://localhost:<порт>/wp-admin`, логін `admin` / `password` (тестові дані wp-env). Кожен worktree
піднімає власне середовище; `autoPort` сам бере вільний порт.

## Правила

1. **Тест першим.** Спершу червоний тест, потім код. Тести не ходять в інтернет: HTTP мокаємо через
   `pre_http_request`, DNS через обгортку. Якщо тест падає, лагодимо код, а не тест.
2. **Кожна лінія працює тільки у своїх папках** (таблиця нижче). Потрібна зміна в чужій папці або в спільному файлі:
   напиши про це в описі PR і зупинись, не правь сам.
3. **Контракт (`contracts/`) не змінюється без тимліда.** Якщо дані не лягають у схему, зупинись і опиши проблему.
4. **Межі безпеки (intent B1–B9) не обговорюються:** тільки GET до білого списку шляхів, ≤ 20 запитів до цілі,
   UA `WP-Zero-Audit/0.1`, перевірка публічного IP на кожному редіректі, згода `consent: true`,
   `permission_callback` з `manage_options`, nonce, sanitize на вході й escape на виході, повні логіни не виходять за межі сервера.
5. **Маленькі коміти, Conventional Commits:** `feat(checks): ...`, `test(ui): ...`, `ci: ...`, `docs: ...`.
   Один логічний крок на коміт. PR тільки коли зелені перевірки твоєї лінії (розділ «Перевірки лінії» в docs/tasks.md).
6. **Без секретів:** жодних ключів, токенів, `.env` у git, логах чи відповідях REST. Ключ LLM тільки в `wp_options`.
7. **Без нових залежностей** у `package.json` / `composer.json` без дозволу тимліда.
8. **JS-імпорти і збірка.** Відносні імпорти в `src/` пишемо з розширенням `.js` (`import { x } from './report.js'`):
   через `"type": "module"` webpack без нього падає, а Jest ні. `npm run build` обов'язковий перед кожним PR, що зачіпає `src/`.

## Хто що змінює

| Власник | Папки й файли |
|---|---|
| lane/checks | `wp-zero-audit/includes/**` (крім `includes/admin/`), `tests/php/**` |
| lane/ui | `wp-zero-audit/src/**` (разом із Jest-тестами поруч із кодом) |
| lane/ci | `.github/**`, `phpcs.xml.dist`, `blueprint.json`, `scripts/**` |
| тимлід (спільне) | `contracts/**`, `docs/**`, `AGENTS.md`, `CLAUDE.md`, `README.md`, `package.json`, `composer.json`, `.wp-env.json`, `phpunit.xml.dist`, `jest.config.cjs`, `eslint.config.cjs`, `wp-zero-audit/wp-zero-audit.php`, `wp-zero-audit/includes/admin/**` |
