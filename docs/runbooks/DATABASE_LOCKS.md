# Database locks: read under the lock, always in the same order

For everybody who writes code that locks rows (`lockForUpdate()`) or decides something inside a transaction.

## Why

Production runs MariaDB (12.3.4 in December 2026) with `READ COMMITTED`: every read shows what others have saved by that
moment. So what was read before a lock ("a seat is free", "nobody has edited this line") can be out of date when it is
saved. The tests' SQLite never shows it.

`config/database.php` sets two things for the app's own connections, and the deploy preflight's line "Database locks" shows
what they really are:

- `READ COMMITTED`, as the live server has it. With a server's usual default, `REPEATABLE READ`, a transaction sees the
  database as it was at its first plain read.
- `innodb_snapshot_isolation` off. MariaDB since 11.6.2 can refuse a save after such an older read with error 1020, "Record
  has changed since last read". It needs `REPEATABLE READ`, so it has not come up on the live server.

So nothing stops an out-of-date save but the rules below.

## The rules

1. **Lock first, then read.** The lock is the first statement of the transaction. What the decision needs is read after it.
2. **Do not trust what was read before the lock**, also not a model you were given or a value kept in memory. Read with
   `lockForUpdate()` what you decide from: a locking read shows the row as it is now, on every server and setting.
3. **A locked count keeps nobody from adding a row.** `READ COMMITTED` locks the rows that are there, not the gaps between
   them. Where a number is limited (seats, devices, labels) or a row may be there only once, lock what the rows belong to
   first: the workspace or the person. A unique index is the second fence.
4. **Change the row you locked**, not the model you were given: take its fields from the locked row, or use
   `Transcript::changeMeta()` for a transcript's notes. Forget what was kept in memory (`Entitlements::forget()`).
5. **Long work stays outside.** Ask a model or an engine first, then lock, then look whether the row is still there and
   still the same run, and save.
6. **What lives in the cache is changed outside the transaction**: the cache may be a table of the same database.

## The order

Two requests that lock the same rows in a different order stop each other (a deadlock). Lock from the top down and leave
out what you do not need:

1. what is used once: a pairing or sign-in code, a card licence, a request link and what was sent through it
   (`request_submissions`)
2. the workspace, then its members' roles and its invitations
3. the person (`users`), then their label lists (`label_lists`)
4. a token the person was given: a practice's speech grants, then a streaming grant
5. the transcript, then its recording's session; a call (`assist_sessions`); a project's file that is only quoted
6. the project (`clients`)
7. everything that hangs on these: files, suggestions, a project's memory and facts; a call's notes before the memory
   lines they wrote

A row with a foreign key counts too: writing into `usage_ledger` or `assist_usage` takes a short lock on its person and
its workspace. So whoever writes there while holding a token locks the person before the token. Moving a recording to
another project locks the recording and then, through the key, the project: never take a project before its recordings.

Deleting a project is the one place that reaches files and facts after the project's row (the database deletes them with
it, and takes the project off its request links and submissions: those are locked first of all). It holds the workspace
before the project. So hold the workspace too (`sharedLock()` is enough) where you lock a file or a fact
before its project.

Several rows of one kind are locked in one query. Where two places still take them one after the other, pass
`attempts: 3` to `DB::transaction()`: the one that loses runs again.

## Tests

`web/tests/Feature/Database/Support/meeting_saves.php` lets two connections meet in one test:

- `saveForEverybody($this)` and `putBackWhatWasThere($this)` around the test
- `meanwhile('/^select .* from devices/', fn () => …)`: somebody else saves right after that query of ours
- `hasToWait(fn () => …)`: whether somebody else has to wait for our lock

Run them on a real server, on an empty database for tests only:
`DB_CONNECTION=mariadb DB_HOST=… DB_DATABASE=… vendor/bin/pest tests/Feature/Database/SavesThatMeetTest.php`
With `DB_ISOLATION="REPEATABLE READ"` in front, once more: a test must not be green only because of the isolation.
