# EchoLedger 2.3.3: release notes

For the GitHub release and the downloads page. Computer only (Mac and Windows). The phone app stays 2.3.0.

## Please update if you record calls on a Mac with macOS 26

This version repairs a mistake in recording: the other person could be missing. It works for new recordings. What is missing
in an older recording cannot be brought back.

- **What was wrong:** on macOS 26 the Mac's sound can be interrupted for a very short moment. After that the other person's
  sound could go missing, wholly or in small pieces, and stay away, while your own voice was still recorded. Versions 2.3.1
  and 2.3.2 noticed only the longer interruptions.
- **What is better now:** EchoLedger also notices the very short ones, and it notices when the other person's sound comes only
  in pieces. It then opens the sound again, by itself, during the recording.

Nothing else changed. On Windows, and on Macs with another version of macOS, recording works as before.

## What we do not promise

- A few seconds of the other person can still be missing around such a moment. While the sound is opened again, a short moment
  of your own voice can be missing too.
- In some cases EchoLedger may not notice that the sound is gone, or notice it late.
- EchoLedger does not mark the place in the recording.

So for an important call on macOS 26, listen to the other person in the recording afterwards.

**Is an older recording affected?** Our notes of 2.3.1 and 2.3.2 named 8.5 seconds as the longest missing piece. Later tests of
three hours on macOS 26, before this repair, had longer ones: up to 39 seconds. In a real call it could be many minutes. If an
important call was recorded on macOS 26 with an older version, listen to several places of it, not only to the end.

## Installing

**Mac:** quit EchoLedger, open the .dmg and drag EchoLedger to Applications (Replace). macOS may say it can't check the
app: open System Settings › Privacy & Security, scroll down and click **Open Anyway**. The first start can ask for your
Mac password once, to keep you signed in: type it and click **Always Allow**.

**Windows:** run the setup file. If Windows shows "Windows protected your PC", click **More info**, then **Run anyway**.

Your recordings and settings stay.
