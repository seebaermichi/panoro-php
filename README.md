# panoro-php

The collector for Panoro: it archives the counters that
[Pan](https://github.com/panphp/pan) keeps in a Laravel app once a night and sends the daily totals to
a Panoro instance, where the usage of several projects is shown in one place.

## What it does

- Pan counts impressions, hovers and clicks of the elements you mark with `data-pan`, as running
  totals in `pan_analytics`.
- Every night `panoro:nightly` moves those totals into `pan_analytics_daily`: one row per day and
  name. It subtracts what it read instead of emptying the table, so nothing counted while it runs is lost.
- Then it sends the rows of the last 7 days to Panoro as absolute values. Panoro overwrites what it
  has for those days, so a repeated or late push counts nothing twice, and an outage of up to
  7 days heals itself.

## What it does not collect

Panoro counts elements, not people. This package sends **only** date, name and three numbers per row.
It collects and sends no visitors, IP addresses, cookies, user agents, page views, user IDs or
timestamps of single events. The visitor's browser talks to your own app only, never to Panoro.

## Requirements

PHP 8.3 or newer and Laravel 11, 12 or 13. `panphp/pan` is installed along with the package.

## Installation

**1. Install the package and create the tables**

```bash
composer require seebaermichi/panoro-php
php artisan install:pan
php artisan migrate
```

`install:pan` publishes Pan's migration; skip it if the app already uses Pan. The package's own
migration for `pan_analytics_daily` is skipped if that table already exists.

**2. Add the token and the address to `.env`**

```dotenv
PANORO_TOKEN=pnr_your-project-token
PANORO_URL=https://panoro.example
```

The token belongs to one project in Panoro and is shown once when it is created. Keep it in `.env`
only; the package never prints or logs it. Production needs the project's **delivery** token; for a
local copy of the app take a **read** token, see [Export for an analysis](#export-for-an-analysis).

**3. Mark what you want to count**

```html
<button data-pan="pricing-buy">Buy</button>
```

Use only `A–Z a–z 0–9 _ -` in names, at most 255 characters. Rows with other names stay in the
archive but are left out of the push.

That is all: the package adds `panoro:nightly` to the app's schedule by itself.

## The scheduler must be running

The nightly run is an entry in Laravel's schedule, so the app needs the usual cron line:

```cron
* * * * * cd /path-to-your-app && php artisan schedule:run >> /dev/null 2>&1
```

No queue worker is needed; archive and push run inside the scheduled command.

## Checking the setup

```bash
php artisan panoro:doctor
```

It checks that Pan is installed and `pan_analytics` exists, that `pan_analytics_daily` exists, that
`panoro:nightly` is in the schedule, that token and address are set, and that Panoro accepts the
token (it shows the project name Panoro knows and whether the token may deliver or only read). It
exits with an error code if something is missing.

## Sending again or backfilling

```bash
php artisan panoro:push                                    # the last 7 days
php artisan panoro:push --from=2026-01-01                  # from that day until today
php artisan panoro:push --from=2026-01-01 --to=2026-01-31  # a fixed range
```

Use `--from` for the first fill of a project that has archived data already, or after an outage
longer than 7 days. Sending a day again is always safe.

## Export for an analysis

```bash
php artisan panoro:export                                    # the 30 days up to yesterday
php artisan panoro:export --from=2026-01-01 --to=2026-01-31  # a fixed range, at most 366 days
php artisan panoro:export --output=numbers.md                # a file of your choice
php artisan panoro:export --output=-                         # standard output
```

`panoro:export` fetches the counters of the project from Panoro as one Markdown document: totals,
events, groups and daily values, with a reading guide (the document is in German). Without `--output`
the file goes to `storage/app/panoro/`, which Laravel's own `.gitignore` keeps out of the repository.
The last day is yesterday at the latest. It needs a Panoro instance that offers the export.

**Use a read token on your own machine.** Panoro knows two kinds of tokens per project. The delivery
token sends and reads and belongs in the `.env` of production. The read token only reads: with it in
your local `.env`, `panoro:export` works, and a local `panoro:push` or `panoro:nightly` cannot
overwrite real days with development numbers.

### The skill `panoro-analyse`

The package brings a skill for [Laravel Boost](https://github.com/laravel/boost). With it, an AI agent
in the app's repository reads the export, finds the place of every name in the code, checks fixed
patterns and reports ranked recommendations, each with a number and a file. It changes no code.

Boost installs skills only from packages you selected. Run this once in the app and pick
`seebaermichi/panoro-php` when it asks for third-party packages:

```bash
php artisan boost:install
```

That adds the package to `packages` in `boost.json`; from then on `php artisan boost:update` keeps the
skill up to date. The package has to be a direct dependency in the app's `composer.json`. In Claude
Code, start the skill with `/panoro-analyse`.

## Configuration

| `.env` | Default | Meaning |
|---|---|---|
| `PANORO_TOKEN` | – | Project token: the delivery token in production, a read token locally. Without it the counters are archived but not sent, without an error. |
| `PANORO_URL` | – | Base address of the Panoro instance. |
| `PANORO_ENABLED` | `true` | `false` switches off both archive and push. |
| `PANORO_ARCHIVE_TIME` | `04:00` | Time of the nightly run, in the app's schedule timezone. |
| `PANORO_PUSH_DAYS` | `7` | How many days back the nightly push reaches. |

To change the file itself: `php artisan vendor:publish --tag=panoro-config`.

The archive dates each run with the day that began 12 hours earlier, so the default run at 04:00
is filed under yesterday. Keep the archive time in the early morning.

## When a push fails

The archive is never touched by a push. A failed push is passed to Laravel's exception handler
(`report()`), so it shows up wherever your app reports errors, and the command prints one line.

- **401, 403, 422:** the token is missing, unknown or revoked, the project is deactivated, the token is
  a read token and cannot send counters, or the input was rejected. Nothing is retried; fix the cause
  and run `panoro:push`.
- **429:** the package waits as long as Panoro asks (at most 60 seconds) and tries a block up to
  3 times.
- **5xx or no connection:** nothing is retried that night; the next night sends the same days again.

## Development

```bash
composer install
composer test
composer analyse
composer format
```

## License

MIT, see [LICENSE](LICENSE).
