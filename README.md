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
archive but are left out of the push. If you would rather have an AI agent work out what is worth
counting, see [The skill `panoro-markieren`](#the-skill-panoro-markieren).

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

A line with `WARN` means that Pan's limit is in the way: Pan stores 50 names by default and silently
drops every new one once `pan_analytics` is full. The command warns when the table is full and a name
can still be missing, and when the allow-list has more names than the limit. The exit code stays the
same. See [Catalogue, allow-list and limit](#catalogue-allow-list-and-limit).

## Catalogue, allow-list and limit

The catalogue is a file in your app, `config/panoro-events.php`. It lists every `data-pan` name with its
meaning; the skill `panoro-analyse` reads it when it evaluates the numbers.

```php
return [
    'pricing-lifetime-clicked' => [
        'where' => 'resources/views/pricing.blade.php, buy button of the lifetime card',
        'meaning' => 'Goes to the payment for the lifetime plan',
        'group' => null,   // shared label of names that belong together
        'high' => 'good',  // what a high value means: good, bad or none
    ],
];
```

One line in `boot()` of the app's `AppServiceProvider` turns its keys into Pan's allow-list. The package
does not do this by itself:

```php
use Pan\PanConfiguration;

PanConfiguration::allowedAnalytics(array_map('strval', array_keys(config('panoro-events', []))));
```

- **With this line, a new name counts only once it is in the catalogue.** Pan drops every other name
  without a message. Write out names with a variable part, one entry per value.
- **The names must fit within Pan's limit.** If the catalogue has more than 50, raise it next to the line
  above: `PanConfiguration::maxAnalytics(max(50, count(config('panoro-events', []))));`
- **Rebuild the configuration cache after each deploy** (`php artisan config:cache`) if the app uses one;
  until then Pan does not know the new names.
- **An empty catalogue blocks nothing.** With an empty allow-list Pan accepts every name.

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

## Skills for AI agents

The package brings two skills for [Laravel Boost](https://github.com/laravel/boost). Boost installs
skills only from packages you selected. Run this once in the app and pick `seebaermichi/panoro-php` when
it asks for third-party packages:

```bash
php artisan boost:install
```

That adds the package to `packages` in `boost.json`; from then on `php artisan boost:update` installs new
skills and keeps them up to date. The package has to be a direct dependency in the app's `composer.json`.
In Claude Code, start a skill with `/panoro-markieren` or `/panoro-analyse`.

### The skill `panoro-markieren`

It decides what is worth counting and sets it up:

1. It finds the goals of the app and all existing `data-pan` names in the code, without asking questions.
2. It presents one finished plan: goals, new and existing names, discarded candidates with the reason,
   and the number of names against Pan's limit. Up to here it changes no file.
3. After your approval it sets the attributes, writes the catalogue, fills the allow-list from it, raises
   the limit if necessary, and reports the result of a final check.

It covers the whole app unless you limit it when you start it, for example
`/panoro-markieren only the publicly accessible pages`. New attributes then appear on those pages only;
existing names stay in the catalogue wherever they are, because the allow-list applies to the whole app.

"Elements, not people" is not negotiable for it: a name is fixed, or its variable part comes from a closed
set in the code, never from the database, an ID or an input. The only leeway is for an existing name
whose stored value the code itself checks against such a set. It never renames existing names, except to
fix a violation of this rule.

### The skill `panoro-analyse`

With it, an AI agent in the app's repository reads the export, finds the place of every name in the code,
checks fixed patterns and reports ranked recommendations, each with a number and a file. It changes no code.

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
