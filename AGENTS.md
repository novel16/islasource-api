# IslaSource Seafoods — Laravel API

## Required workflow and current scope
- Use the installed **Ponytail** skill for coding, dependency selection, refactoring, and reviews: root-cause fixes, native Laravel capabilities, minimum necessary complexity.
- Use the applicable installed **Superpowers** skills, including `using-superpowers`, `systematic-debugging`, isolated parallel work when useful, and `verification-before-completion`. Read current skill files from the installed plugins; user instructions take precedence.
- The current authorized phase covers admin API authentication and product management with its Next.js admin integration. Use Sanctum bearer tokens, Form Requests, API Resources/Collections, policies, and focused services for business logic. Preserve the configured database and existing records. Other business-data integration, the public storefront backend, categories CRUD, and live payment services remain separate phases.
- Product routes use the existing bearer-only active-admin middleware, `admin-api` limiter, no-store response middleware, and `ProductPolicy`. Keep list input in `IndexProductRequest`, create/partial PATCH validation in `SaveProductRequest`, responses in `ProductResource`/`ProductCollection`, and transactional mutations in `ProductService`.
- `product_slugs` is the unique registry for both current and historical slugs, including archived products. Claim slugs and mutate products in one transaction; never release or reassign another product's reservation. A product may reuse its own historical slug. Detail resources include prior slugs; list resources avoid loading histories. Public redirect resolution is deferred until storefront integration.
- Products archive with soft deletes only. Uploads use the native public disk and generated names, allow JPEG/PNG/WebP up to 5 MiB, and fail when storage fails. Product/OG image paths allow only the four supplied assets or existing generated raster uploads. Keep images after archive or replacement because other products/OG metadata may reference them; cleanup is a future phase.
- Product migrations are additive. Tests must use the forced in-memory SQLite configuration in `phpunit.xml`; never migrate, reset, or seed the configured development database as part of testing. Read `.codex/products-contract.md` for the exact product wire contract.

## Backend implementation rules
- The public business name is **IslaSource Seafoods**; Bantayan Island remains its sourcing location. Keep that distinction in future business settings, email templates, quotations, and public metadata.
- Keep this Laravel API independent of the two Next.js apps. Admin authentication uses **Laravel Sanctum personal access bearer tokens**, not session cookies, SPA cookie authentication, or JWT.
- Require `Authorization: Bearer <token>` on protected admin endpoints. Configure token-only guards without session fallback; implement expiry, revocation, rate limits, policies, and resource ownership checks.
- Customers can submit RFQs without an account. Secure private customer quotations/orders using scoped expiring access links or equivalent verification, never reference-number secrecy alone.
- Keep supplier pricing, margins, internal notes, and personal data out of public API resources. Validate requests with Form Requests and authorize writes with policies.
- Laravel owns quotation calculations, quote revision/expiry rules, order transitions, amounts due and payment status. Use integer centavos or fixed-decimal arithmetic; never trust client totals.
- PayMongo QR Ph secrets stay server-side. Verify webhook signatures, amounts and currency; enforce idempotency and handle expiry/retries/late payments. Provider webhooks use provider verification, not admin bearer authentication.
- Products, categories and public pages need unique slugs plus `meta_title`, `meta_description`, OG fields, optional canonical override, publication and indexability. Preserve slug changes with redirects. Images need alt text.
- RFQs, quotations/versions, orders, payment obligations/attempts and fulfillment have separate statuses. Preserve immutable snapshots of accepted specs/prices.
- Keep controllers focused on HTTP coordination. Put validation in Form Requests, response field allow-lists in API Resources/Collections, authorization in policies/middleware, and authentication/business operations in focused services. Prefer Eloquent and native Laravel features; avoid generic repository layers, speculative packages and multi-vendor features.
- When API implementation is authorized, run appropriate Laravel tests/checks and inspect actual results before reporting completion.

<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.4. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain—don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.

=== tests rules ===

# Test Enforcement

- Add or update tests for behavior and logic changes when a test provides meaningful regression coverage.
- Pure copy, styling, and layout-only changes do not require new or updated tests.
- When test coverage applies, run the affected tests and ensure they pass.
- Test the changed behavior and its important failure modes, but do not add tests beyond them.
- Read the `testing-best-practices` skill before writing tests.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== pest/core rules ===

# Pest

- This project uses Pest. Create tests with `php artisan make:test --pest {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.
- Do not delete tests or test files without approval. They are part of the application.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/pest` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

</laravel-boost-guidelines>
