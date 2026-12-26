# EchoLedger 2.3.0: release notes

For the GitHub release and the downloads page. Phone (Android) and computer (Mac and Windows), all three 2.3.0.

Only what every customer gets with these files is listed. What waits for a switch in Admin (the new name Call Assistant,
the new Projects, labels, screen help and the others in [LAUNCH_DAY.md](../runbooks/LAUNCH_DAY.md), step 4) is in
[release-notes-next.md](release-notes-next.md) and is announced when its switch goes on.

## Please update before 14 January 2027

**Live Translate stops in version 2.2.0 and older on 14 January 2027, 10:00 UTC.** The company that translates the
speech changes how apps connect to it. Version 2.3.0 connects the new way. Recording is not affected.

## What's new

### Phone and computer

- **Live Translate** connects the new way, so it keeps working after 14 January.
- **Live captions** go on after a break in the connection.
- **Calls:** a call you stopped by hand is not recorded again by itself while it goes on.

### Phone

- **Recordings are safer:** a recording is kept when the app closes in the middle of it. When the sound of a call breaks
  off, what was recorded is saved and the app says so.
- **Search** shows every line found in a recording, with your words marked.
- **My links:** every share link you made, in one list, with Revoke.
- **Speakers:** name everyone in a recording at once.
- **Follow** keeps the line that is playing in view.
- **Save audio** from a recording's Share sheet, and **Empty Trash** in one step.
- **App lock** can wait 15 minutes or 1 hour.
- **Settings › Privacy** has a switch for error reports: turn it off and the app sends us none.

### Computer

- **Mac:** when the sound of the other side gives nothing, the recording goes on with your microphone.
- **Windows:** the captions window and the assistant's card show on the screen again, and come back by themselves if
  their page stops.
- **Calls in the browser:** EchoLedger asks whether to record, and leaves a way back when you miss the question.
- **Windows on Arm** has its own setup file.

## Installing

**Mac:** quit EchoLedger, open the .dmg and drag EchoLedger to Applications (Replace). macOS may say it can't check the
app: open System Settings › Privacy & Security, scroll down and click **Open Anyway**. The first start can ask for your
Mac password once, to keep you signed in: type it and click **Always Allow**.

**Windows:** run the setup file. If Windows shows "Windows protected your PC", click **More info**, then **Run anyway**.

**Android:** this version cannot install over 2.2.0, because it is signed with our final key.

1. Open the old app with internet on and look at the Library. Press Transcribe on calls that wait for "Transcribe or
   Delete". Wait until no recording says "Waiting to upload", "Uploading", "Upload failed" or "On this phone only".
2. Uninstall the old EchoLedger. **What is not uploaded is lost with it**, and so is the list of your last dictations.
3. Open the new .apk, tap **Install**, and sign in again.

Later versions install over this one.
