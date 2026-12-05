# Clinic app

PHP 8.2+, no framework, no composer. Web root is `public/` only.

## What is built

| Area | State |
|---|---|
| Auth (login, logout, lockout, password change, session timeouts) | done |
| RBAC (`can()` + route permissions, default deny) | done |
| Dashboard | shell (KPIs empty until the modules fill them) |
| العملاء والحيوانات (clients + animals + visit list) | done |
| Appointments, visits, stock, invoices, reports, settings | not built (nav shows «قريبًا») |

## Run locally

After `install.php` has created `config/database.php`:

    php -S localhost:8000 -t public public/index.php
    # open http://localhost:8000/

## Tests

    php tests/run.php                      # SQLite temp file, no setup needed
    CLINIC_TEST_DRIVER=mysql CLINIC_TEST_HOST=127.0.0.1 CLINIC_TEST_PORT=3306 CLINIC_TEST_USER=root CLINIC_TEST_PASS=... php tests/run.php
    CLINIC_TEST_DRIVER=pgsql CLINIC_TEST_HOST=127.0.0.1 CLINIC_TEST_PORT=5432 CLINIC_TEST_USER=postgres CLINIC_TEST_PASS=... php tests/run.php

The runner creates a throwaway database (`clinic_test_<random>`) and drops it at the end; it never touches the real one.

## Routes (clients module)

    GET  /clients                  list + search (q, page)      owner.read | patient.read
    GET  /clients/new              form                         owner.write
    POST /clients                  create                       owner.write
    GET  /clients/{id}             one client, animals, visits   owner.read | patient.read
    GET  /clients/{id}/edit        form                         owner.write
    POST /clients/{id}             update                       owner.write
    GET  /clients/{id}/animals/new animal form                  patient.write
    POST /clients/{id}/animals     create animal                patient.write
    GET  /animals/{id}/edit        animal form                  patient.write
    POST /animals/{id}             update animal                patient.write

A route with no `->public()` / `->authenticated()` / `->perm()` is denied.

## Animal form: breed follows species

The breed select only offers breeds of the chosen species. `public/assets/app.js` (plain JavaScript,
no library) rebuilds the list when النوع changes, and clears a breed that belonged to the old species.
The rule is enforced on the server too: `ClientsController::animalErrors()` looks up the breed's
`species_id` and returns the inline Arabic error "السلالة المختارة لا تنتمي لهذا النوع." when it does not match,
so a form posted by hand, or with JavaScript off, cannot store a cat with a dog breed.
Breed is the only lookup in this form that depends on species; coat types and microchip registries are
not species-specific.

## Create or reset a user

    CLINIC_PASS='a long password' php bin/create-user.php --username=dr.sara --name="Dr Sara" --role=veterinarian --must-change
    CLINIC_PASS='a long password' php bin/create-user.php --username=dr.sara --reset

## Layout

    public/          the only web root (index.php + assets)
    src/             Core (framework-free), Http/Middleware, Controllers, Repositories
    templates/       plain PHP templates, Arabic RTL
    migrations/      schema (mysql, pgsql, sqlite) + seed
    storage/         logs, sessions, rate-limit counters (outside the web root)
    config/          app.php (not secret), database.php (secret, never committed)
    bin/             create-user.php, test.php
    tests/           runner + cases

See the Arabic code map (PDF) for every class, route, query and the tests.

## Vaccination follow-ups (متابعة التطعيمات)

`GET /follow-ups/vaccinations` — one row per animal + vaccine, taken from the **latest** vaccination of that
vaccine for that animal, listed when its `next_due_on` is on or before today + the clinic's window.
Deceased animals and soft-deleted patients/clients never appear; inactive clients do, tagged «غير نشط».

The window is the setting `vaccination_due_days` (default 7, allowed 1..90), edited at `GET/POST /settings`
(permission `settings.manage`, the clinic owner only — the manager role does not hold it). It is read on
every request, so a change shows on the next page load with no cache to clear.

«تم التواصل» posts to `/follow-ups/vaccinations/contact` (permission `vaccination.write`): it appends one row to
`vaccination_followups` with `contacted_by`, `contacted_at`, `outcome` (`booked` / `refused` / `no_answer`) and an
optional note. The log is append-only; the list shows the latest call per row. The server re-checks that the
vaccine is still due before writing, so a stale form cannot log the wrong animal.

## CSV export of clients

`GET /clients/export?status=active|inactive|all&q=...` — every row that matches the current filter and search,
not just the page on screen (same WHERE clause as the list). UTF-8 with a BOM so Excel opens the Arabic correctly,
Arabic header row, and an `owner.exported` audit row with the row count and the filters.

## Appointments (المواعيد)

    GET  /appointments                one clinic day + week strip    appointment.read
    GET  /appointments/new            booking form                   appointment.write
    POST /appointments                book                           appointment.write
    POST /appointments/{id}/status    booked|arrived|done|cancelled|no_show   appointment.write

The day is the clinic's day: a date is turned into a UTC range before the query, so «مواعيد اليوم» follows
`Africa/Cairo` while every timestamp stays UTC. Two appointments for the same doctor cannot overlap (the check
uses start + duration and ignores cancelled ones); the interval arithmetic is written per engine. Every status
change is an `appointment.status_changed` audit row with the old and the new value, and there is no delete.

This screen is for reception: it reads the client, the animal's name, the time, the doctor, the reason and the
status, and nothing clinical, so `appointment.write` can be given to the receptionist. Booking is reachable from
the client page, from an animal card and from the follow-up list, each one opening the form with the client fixed.

## Booking form: finding the client

A clinic has more clients than a select can hold, so the form is two steps: **١. العميل** is a text box that
filters as you type, and **٢. الموعد** appears once a client is chosen, with that client's animals in the list.

    GET  /appointments/clients?q=        JSON: id, name, mobile, animal_count      appointment.write
    GET  /appointments/animals?owner_id= JSON: id, name, species                   appointment.write

Both answer with the client's identity only, because reception calls them: no note, no visit, no clinical column.
A name that starts with the typed text sorts before a name that merely contains it; a mobile number matches too.

Without JavaScript the same form works through plain GETs: submitting the search reloads the page with the
matching clients printed, each match is a link that reloads it with that client chosen, and «تحديث القائمة»
reloads it again with the client's current animals. `public/assets/app.js` only saves those reloads.

The pairing is enforced on the server, not in the screen: `AppointmentsController::animalBelongsTo()` refuses an
animal that is not that client's, so a hand-posted form cannot book someone else's animal.

## Times on screen

Every time on screen is 12-hour with an explicit ص/م, and a range is written as Arabic words:
«من 9:30 ص إلى 10:00 ص». Never «09:30 – 10:00» — in an RTL page that reads backwards, and a bare 09:30 says
nothing about morning or evening.

    ar_time()        a clock inside prose            9:30 ص
    ar_time_range()  a range as words                من 9:30 ص إلى 10:00 ص
    ar_time_html()   a clock alone in a cell         <bdi dir="ltr">9:30 ص</bdi>
    ar_datetime()    a timestamp that has a date     2026-11-20 · 10:30 م

`ar_time_html()` and `ar_datetime()` wrap the value in `<bdi dir="ltr">` so the bidi algorithm cannot push the ص to
the wrong side of the digits when the cell holds nothing else.

The booking form asks for hour (1–12), minute and ص/م instead of `<input type="time">`, which renders in the
browser's own locale («09:00 AM» on an English Windows, «09:00» on another). The server builds `HH:MM` from the
three and still accepts a hand-posted `HH:MM`.

Storage is untouched: every timestamp is UTC `Y-m-d H:i:s`, and the conversion happens at render time in the
clinic's timezone, summer time included (a May visit is +3 in Cairo, a November one +2).

## Upgrading an existing installation

`php bin/upgrade.php` — idempotent. 0002 adds `owners.status`, 0003 adds the `manager` role and its 19 permissions,
0004 creates `vaccination_followups`. New installations get all of it from `public/install.php` and must not run this.

## Running an upgrade on a real install

`public/install.php` creates the app user (`clinic_app`) with per-table DML only — SELECT / INSERT / UPDATE / DELETE,
no ALTER and no CREATE. That is deliberate: the account the web app uses cannot change the schema.
`bin/upgrade.php` therefore takes a database account allowed to change the schema **from the environment**, so
`config/database.php` never has to be edited:

    Windows (cmd):
      set CLINIC_ADMIN_USER=root
      set CLINIC_ADMIN_PASS=your-admin-password
      php bin\upgrade.php

    Windows (PowerShell):
      $env:CLINIC_ADMIN_USER="root"; $env:CLINIC_ADMIN_PASS="your-admin-password"; php bin/upgrade.php

    Linux / macOS:
      CLINIC_ADMIN_USER=root CLINIC_ADMIN_PASS='your-admin-password' php bin/upgrade.php

`CLINIC_ADMIN_HOST` and `CLINIC_ADMIN_PORT` override the host and port for that connection only, when the admin
account lives elsewhere.

When an upgrade creates a table it also grants the app user the same privileges `public/install.php` would have
given it (append-only tables get SELECT and INSERT; everything else SELECT, INSERT, UPDATE, DELETE), on the host
patterns the installer created, and prints what it granted. Without that, a table created after the install has no
grant at all and every page touching it answers 500. `php tests/upgrade_grants.php` proves it end to end against
MySQL or PostgreSQL: it builds a database at the old schema with an app user limited to the old tables, runs the
upgrade as an admin, then writes to the new table as the app user. Without `CLINIC_ADMIN_USER` the script uses the app credentials; if those cannot change
the schema it stops with the exact GRANT statement to run instead of a stack trace, and changes nothing.
Data steps (the manager role and its permissions) always run through the app credentials.
SQLite needs none of this: the file is the database, and the upgrade only adds what is missing.
