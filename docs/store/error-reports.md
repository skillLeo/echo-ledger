# Error reports: Data safety answers

The phone app sends error and crash reports to Sentry (EU data region), our service provider, so we can find and fix
faults. Settings › Privacy & data › **Send error reports** turns them off (on by default). A build without the phone
project's DSN sends nothing.

## What a report carries

- The error's type and where in our code it happened (the stack), the release and app version.
- The phone's maker and model and the Android version.

Never: the error's text, transcripts, audio, names, emails, phone numbers, contact or caller names, internet addresses,
request contents, the device's name or ids, screenshots or the screen's layout. No account id or install id. No
sessions, performance data or breadcrumbs. The phone removes all of this before a report leaves it
(`mobile/app/src/main/java/com/echoledger/mobile/reports/ErrorScrub.kt`).

## Play Console: App content → Data safety

Change two answers; everything else stays as it is.

| Play data type | Collected | Shared | Processed ephemerally | Required or optional | Purposes |
|---|---|---|---|---|---|
| App info and performance → Crash logs | Yes | No | No | Optional (users can turn it off) | Analytics |
| App info and performance → Diagnostics | Yes (already) | No | No | Optional | App functionality, Analytics |

- **Shared: No.** Sentry processes the reports on our behalf, which Google does not count as sharing.
- **Not used for tracking or advertising.** Reports carry no user or device id.
- The privacy policy names Sentry and what the apps send (`/privacy#app-error-reports`, "Error reports from the apps");
  set `SENTRY_DSN_PHONE` for a release only once that paragraph is live.
