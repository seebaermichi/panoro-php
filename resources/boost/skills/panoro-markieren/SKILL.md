---
name: panoro-markieren
description: "Decide which elements of this app get a data-pan attribute, present the finished plan once for approval, then set the attributes, write the event catalogue config/panoro-events.php, fill Pan's allow-list from it and check the result. Use when the user asks what to count or track with Pan or Panoro, wants to add, extend or check data-pan markers or the event catalogue, or types /panoro-markieren, optionally limited to a part of the app such as the public pages. Changes no file before the approval."
license: MIT
metadata:
  author: seebaermichi
---

# Mark an app for Panoro

Pan counts the elements marked with `data-pan`, Panoro shows the daily totals. This skill decides what is worth counting in this app, sets the markers after one approval and records them in a catalogue. Its counterpart `panoro-analyse` reads that catalogue when it evaluates the numbers.

Work through the steps in order. Steps 1 to 6 only read; steps 7 to 9 follow after the approval. Write the plan, the texts in the catalogue and the report in the language the project uses with its developers (`CLAUDE.md`, `README.md`, the user's messages).

## Ground rules

- **No questions before the plan.** Find the goals of the app yourself, in the code and the documents. Where something stays unclear, decide, and name the assumption in the plan.
- **Decide, do not suggest.** The plan is finished work with one decision per element, not a list to choose from.
- **No file changes before the approval.** That includes the plan itself: it is your answer, not a file. Until then run no command that writes to the project or its database. Approval is the user's explicit yes to the plan you presented in step 6. An earlier "just do it" is not one. If nobody can answer, stop after the plan.
- **Existing names stay.** Never rename one, or its numbers stay behind under the old name. The only exception is a violation of the next rule.

### Elements, not people (not negotiable)

A name says which element was displayed or clicked, never who did it. No request, goal or shortage of time makes an exception.

**Every name is written out in the code, or its variable part comes from a closed set in the code.** A closed set is a list the developers wrote down and that changes only with a commit: the cases of an enum, the keys of an array in `config/`, the entries of a literal list, the branches of a condition.

**Never part of a name:**

- values from the database, even if there are only a few of them today, such as categories, tags or plans that are stored as rows
- IDs, UUIDs, slugs and tokens, whether of users, orders or content, and hashes of them
- input, search terms, names, email addresses, parts of the URL, query parameters
- configuration that is itself filled from `env()` or the database
- anything that describes the person instead of the element, such as role, country, language, age group or test group, even if the set is closed

**What counts is where the value comes from when the marker is set.** A closed set handed from PHP to the frontend, as a prop or as JSON, stays a closed set. A value that was stored in the database or came in with a request is a value from there, even if it was a constant once. An existing name with such a part is acceptable only if the code compares the value with a closed set and sets no marker when nothing matches. Name the line that does this. This never excuses an ID or anything that describes the person. "Only these values occur" is not such a check, and neither is the allow-list: the browser would still send the name. New names never use such a value; choose between fixed names instead (`match`, a literal map).

The rule is secured three times: when you decide (step 3), by Pan's allow-list (step 7), and in the final check of every marker, old and new (step 8).

## Scope: the whole app or a part of it

Without a limit the skill covers the whole app. The user may limit it when starting it, for example "only the publicly accessible pages". Then:

- **New markers appear only on pages in scope.** Which pages these are follows from routes and middleware, not from file names. "Publicly accessible" means that anyone can open the page without signing in and without a personal link: sign-in and registration pages belong to it, pages behind a sign-in, a signed link or a token do not.
- **Shared components** such as a header or a footer also appear on pages out of scope. Mark an element in them only if the marker is left out there: set it from the page in scope, or bind it to a condition such as `@guest`. Such a condition only decides whether the marker is there; it never becomes part of the name. If neither is possible without a detour, discard the element and say why.
- **Goals still come from the whole app.** If a step towards a goal is out of scope, name it in the plan as deliberately not marked, and mark the last element in scope that leads to it.
- **Existing names, catalogue, allow-list and final check always cover the whole app.** The allow-list applies everywhere: a name that is missing in it is no longer counted, in scope or not.

## Step 1: Find the goals

Work out what the app wants to achieve: what it sells or offers, and what a successful use looks like. Read the pricing page, purchase and sign-up paths, roles, feature lists in `config/`, `README.md`, `CLAUDE.md`, plans and strategy papers. Note for each goal the file that shows it. Usually two to five goals are enough.

## Step 2: Take stock

1. **Routes, pages, components:** `php artisan route:list --except-vendor -v`, which also shows the middleware. It leaves out routes that packages register, often sign-in and registration (Fortify); find those with `php artisan route:list --only-vendor -v` and keep the ones whose views belong to the app. Then read the Blade, Livewire, Vue, React or Svelte files behind them. Follow the paths that lead to the goals.
2. **Existing markers:** search the app's own code, not dependencies, built assets or tests:

   ```bash
   git grep --untracked -nE "data-pan|dataPan|dataset\.pan|dataset\[" -- . ':!/tests' ':!/public' ':!*.md' | cut -c1-300
   ```

   Git leaves out what the project ignores, such as `vendor` and `node_modules`, and includes views published to `resources/views/vendor`. Exclude further folders only if they hold tests or built files. `cut` shortens minified lines; if a hit shows no marker, open the file, because the marker may be in the part cut off.
3. **Every name a marker can produce.** Markers come in four forms:
   - **literal:** `data-pan="name"`
   - **built in place:** `` :data-pan="`blocked-${feature.key}`" ``, `data-pan="buy-{{ $size }}"`
   - **handed over:** `:data-pan="buyPan"`, a prop, a computed value, a PHP variable, a function parameter
   - **set by script:** `setAttribute('data-pan', …)`, `dataset.pan = …`

   Follow each variable part back to where its values are written, through props, controllers and responses, and include every branch. Write out one name per value, and take the total from the written-out list instead of adding up in your head. Do not stop at the first file: a value that looks like a list in the template may come from the database. If there is no closed set at the end, it is a violation and belongs in the plan with its fix.
4. **Catalogue, allow-list and limit:** `config/panoro-events.php`, and all calls of `PanConfiguration::allowedAnalytics()`, `maxAnalytics()` and `unlimitedAnalytics()`. Without such a call Pan allows every name and stores 50.
5. **Cross-check:** if there is an export in `storage/app/panoro/`, compare its names with yours. A counted name you did not find is either gone (`git log --oneline -S'name'`, for built names with the fixed part) or you missed a place. Use only the names; evaluating the numbers is the job of `panoro-analyse`.

## Step 3: Decide on the elements

Go through these categories:

1. **Steps on the way to a goal:** for example the price card, the buy button, the confirmation
2. **Offers and prompts,** always as a trio: shown, accepted, dismissed. If there is no way to dismiss it, say so instead of inventing one.
3. **Locks and dead ends:** a locked feature, an empty state, an error message
4. **Navigation** whose use is in doubt
5. **Features** whose use decides whether they are extended or removed

Check every candidate against "Elements, not people". One that fails is discarded and listed in the plan with the reason, unless fixed names answer the same question.

What a marker can tell depends on where it sits:

- **An impression means "in the document and not hidden by `display: none`".** Elements moved off the screen, transparent ones and dialogs that are only covered count on every page load. Put a `-shown` marker inside the part that is rendered only when it is displayed (`v-if`, `@if`).
- **A click counts only for the innermost marked element.** Clicks on a button with its own marker do not count for the marked container around it.
- **Pan counts each name once per page load** until the element leaves the document. Two elements with the same name are counted as one, so give each place its own name. A component that appears on several pages is one place, unless the question is about the page.
- **A control inside an element that is always in the document,** such as the buttons of a covered dialog, has page loads as impressions. Its click rate says nothing; compare its clicks with the impressions of the `-shown` marker, and say so in `meaning`.
- **Do not count page views in disguise:** no marker on `body`, a layout or a page wrapper. Mark the element the question is about.

## Step 4: Leave out the rest

Every element you decide on names the question it answers and what would be done differently depending on the answer. Without such a question it gets no marker. Fewer markers are easier to read and stay below Pan's limit.

## Step 5: Name them

- Scheme `area-element-action`, for example `pricing-lifetime-clicked`, in English unless the existing names use another language
- Endings: `-shown` for something displayed, `-clicked` for the accepting or only click, `-dismissed` for closing or declining. A variable part goes before the ending: `feature-export-clicked`. The three names of a trio differ only in the ending, because Panoro's export finds groups by the equal stem. If one of the three exists already under another name, it keeps that name; add only what is missing, and use `group` in the catalogue to tie them together.
- Only `A–Z a–z 0–9 _ -`, at most 255 characters. Pan rejects the whole request, with all events in it, if one name contains anything else. Do not let two names differ only in upper and lower case.
- Existing names that deviate are mentioned in the plan and stay as they are.

## Step 6: Present the plan, then wait

Give the plan as your answer, with these sections:

1. **Goals:** each with the file that shows it, and the assumptions you made. With a limited scope also the pages in scope, each with its route, and the areas left out
2. **New elements:** name, file, element, category, the question it answers
3. **Existing names:** all of them, dynamic ones written out per value with the source of the values; deviations from the scheme; gaps, meaning questions from step 3 that nothing answers so far
4. **Violations** of "Elements, not people" in the existing code: `file:line`, where the value comes from, and the fix (remove the marker, or replace it with fixed names). Names in an existing allow-list count too; they are left out of the catalogue. Say "none" if there are none.
5. **Discarded candidates,** each with the reason
6. **Number of names:** existing + new = total, each counted from the lists above, against the limit in force. If the total is higher, say so and name the new limit. If the existing names alone are more than the limit, say that too: Pan may be dropping names already today.
7. **What will be changed:** all files, among them the catalogue and the service provider, tests the project's rules require, and comments that become wrong, such as "add an entry here, no other change needed" at a list whose values are part of a name. Add this sentence in substance: a violation that only the final check finds is fixed in the same way and named in the report.

End with the request to approve the plan or name changes. If changes are requested, present the changed plan and wait again.

## Step 7: Apply the approved plan

Change only what the plan names. If its lists and its numbers disagree, the lists apply; say so in the report. Look at `git status` first and leave uncommitted work of others alone. Do not commit unless you are asked to.

**1. Markers.** Fix the violations, then set the new attributes. A marker on a component reaches the page only if the component passes attributes on (`$attributes` in Blade, a single root element in Vue); otherwise set it inside the component.

**2. Catalogue** `config/panoro-events.php`: every name, existing and new, dynamic ones written out.

```php
<?php

// The events Pan may count in this app. Pan's allow-list is filled from the keys:
// a new data-pan name counts only once it has an entry here.
return [
    'pricing-lifetime-clicked' => [
        'where' => 'resources/views/pricing.blade.php, buy button of the lifetime card',
        'meaning' => 'Goes to the payment for the lifetime plan',
        'group' => null,
        'high' => 'good',
    ],
    'trial-banner-dismissed' => [
        'where' => [
            'resources/js/components/TrialBanner.vue, close button',
            'resources/js/pages/ListPage.vue, close button of the inline banner',
        ],
        'meaning' => 'Closes the offer of a trial',
        'group' => 'trial-banner',
        'high' => 'bad',
    ],
];
```

- `where`: file and element, without a line number, because those go stale. A list if an existing name sits in several places.
- `meaning`: what is displayed, or what the click does
- `group`: one shared label for names that belong together, such as a trio, normally their common stem; otherwise `null`
- `high`: what a high value means, `good`, `bad` or `none`. It rates the clicks of something one can click, and the impressions of something that is only displayed. `-dismissed` is `bad`, a displayed error or dead end is `bad`. A locked feature that one can click and that leads to an offer is `good`: the click shows interest. The `-shown` name of an offer is `none`: it is the base for comparing the other two, and its click rate says nothing.

Keys and the values of `high` are English. Use fixed values only, no `env()`, `__()`, closures or queries: the file must survive `config:cache`, and the names must be readable in it. If the catalogue exists already, keep its entries, add the new ones and remove those the plan lists as gone.

**3. Allow-list,** in `boot()` of the app's `AppServiceProvider`:

```php
PanConfiguration::allowedAnalytics(array_map('strval', array_keys(config('panoro-events', []))));
```

with `use Pan\PanConfiguration;`. `strval` is needed because PHP turns keys of digits into numbers and Pan compares strictly. The `[]` keeps the app running while a configuration cache from before this change is still in place. If the app sets an allow-list already, move its names into the catalogue and replace the call; for a name without a place in the code, `where` says so. Leave out the names the plan lists as violations.

**4. Limit,** only if the catalogue has more names than the limit in force:

```php
PanConfiguration::maxAnalytics(max(50, count(config('panoro-events', []))));
```

`50` stands for the limit in force so far. Replace an existing lower call. Leave a sufficient limit and `unlimitedAnalytics()` as they are.

**5. Assets:** if the app builds its frontend, build it the way the project does, or tell the user to.

## Step 8: Final check

A step of its own, not a glance at the diff. Do every point and note its result:

1. **Elements, not people:** repeat the search from step 2, open every hit, old and new, and follow every variable part to its source again. Fix a violation as in step 7 and report it; never leave it in place. If its name was counted before, say that rows with it may exist in `pan_analytics`, `pan_analytics_daily` and Panoro. Deleting them is the user's decision.
2. **Code against catalogue:** every name the code can produce has an entry. Build the list afresh from the search: literal names from the hits, the others written out per value from their source, not copied from the catalogue. Then compare both lists in both directions with a command.
3. **Catalogue against code:** every entry has its place in the code, except names taken over from an old allow-list.
4. **Allow-list as loaded:** must print `true` and a number above 0. If `bootstrap/cache/config.php` exists, run `php artisan config:clear` first.

   ```bash
   php artisan tinker --execute 'var_dump(Pan\PanConfiguration::instance()->toArray()["allowed_analytics"] === array_map("strval", array_keys(config("panoro-events"))), count(config("panoro-events")));'
   ```

5. **Limit:** the number of names is not above `max_analytics` from the same `toArray()`.
6. **Tests:** run the existing tests that cover the files you touched, and the project's formatter on them, if there is one. Browser tests that need their own servers or database may be left to the user; name them in the report.

With a limited scope, add a seventh point: no new marker is rendered on a page out of scope. Follow every new marker in a shared component or layout to all pages that use it.

If a point fails, fix it and repeat the check from the start.

## Step 9: Report

- What was set: number of new names, changed files, violations fixed
- **Result of the final check,** one line for each point, with the numbers. A point you could not check is reported as not checked, with the reason.
- What the user has to know:
  - After the deploy the configuration cache has to be built again (`php artisan config:cache`), if the app uses one. Until then Pan does not know the new list.
  - A new `data-pan` name counts only once it is in the catalogue. Without an entry Pan drops it silently.
  - An empty catalogue does not block anything: with an empty allow-list Pan allows every name.
  - `php artisan panoro:doctor` warns when Pan's limit is reached or too low for the allow-list.
  - The first complete day of numbers is the day after the deploy; then `panoro-analyse` can evaluate them.
