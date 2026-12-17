# TCC Purrtal

## Latest verification

See [16 December module audit and fixes](MODULE_AUDIT_2026-12-16.md) for corrected reviewer access, migration compatibility, updated regression fixtures, the complete file list and final results: 227 JavaScript tests, 92 backend tests and the production build passed. Changes remain local.

## Task Module documentation

Current Task rubric: maximum 10 raw points (Time 2 + Priority 7 + Returns 1), with all earned points credited to the final completer. Low can earn up to 3. See the scoring reference for the confirmed rules and versioned recalculation.

- [Leaderboard scoring](../docs/task-module-scoring.md): approved rubric, settings, evidence, handovers, audit trail, permissions and validation.
- [Task workflow](../docs/task-module-flowcharts.md): task lifecycle and review permissions.

## Ticketing system documentation

- [FAQ editing and approvals](FAQ_APPROVALS.md): IT staff edit requests, supervisor approval/publishing/deletion, optional troubleshooting checklists, schema, concurrency and tests.

24 November update: per-priority leaderboard points and descriptions; awards freeze the priority/score at resolution, with audited historical backfill and separate resolution counts. See the ticketing guide and code map.

Current implementation reference, audited 19 November 2026:

- [Ticketing guide](TICKETING.md): screens, permissions, lifecycle, fields, filters, XLSX, schema and operations.
- [SLA reference](SLA_IMPLEMENTATION.md): targets, timing, hour-based priority settings, milestone preservation, supported lifecycle transitions, alerts and compliance.
- [Frontend/backend code map](TICKETING_CODE_MAP.md): source files, entry points, migrations and tests.
- [Change history](TICKETING_CHANGELOG.md): implemented changes and superseded behavior.

Latest documented behavior: supervisor-managed priorities use support hours; additional priorities populate ticket controls automatically, use default styling, and can be removed by supervisors: unused priorities are deleted, used ones archived and restorable. Historical references and at least one active priority are preserved. SLA pause/resume is unavailable to every role; legacy resumption, paused display fields and pause-reason configuration were removed on 16 December 2026.

Ticket access now follows positions: IT Team Leader gets the supervisor workflow, other IT positions get the member workflow, and other/missing positions get the employee workflow. The Executive Vice President position retains leaderboard viewing regardless of portal role. The obsolete IT-specific database roles were removed and test accounts use employee plus their IT position.

Recent updates also cover clickable workload filters with resolver attribution, separate IT notification feeds, selected-ticket deep links, closure notifications, and focused regression scripts.

Keep these documents updated with ticketing code changes; the guide includes the maintenance checklist. The original framework information follows.

---

<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework. You can also check out [Laravel Learn](https://laravel.com/learn), where you will be guided through building a modern Laravel application.

If you don't feel like reading, [Laracasts](https://laracasts.com) can help. Laracasts contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

## Laravel Sponsors

We would like to extend our thanks to the following sponsors for funding Laravel development. If you are interested in becoming a sponsor, please visit the [Laravel Partners program](https://partners.laravel.com).

### Premium Partners

- **[Vehikl](https://vehikl.com)**
- **[Tighten Co.](https://tighten.co)**
- **[Kirschbaum Development Group](https://kirschbaumdevelopment.com)**
- **[64 Robots](https://64robots.com)**
- **[Curotec](https://www.curotec.com/services/technologies/laravel)**
- **[DevSquad](https://devsquad.com/hire-laravel-developers)**
- **[Redberry](https://redberry.international/laravel-development)**
- **[Active Logic](https://activelogic.com)**

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
