# EchoLedger 2.3.1: release notes

For the GitHub release and the downloads page. Computer only (Mac and Windows). The phone app stays 2.3.0.

## Please update if you record calls on a computer

This version repairs recordings in which sound could be missing.

- **Mac with macOS 26:** when the Mac's sound stopped for a moment during a recording, the other person could be missing
  from then on, while your own voice was still recorded. EchoLedger now notices this and connects to the sound again. The
  moment of the stop itself, and about a second of the other person, can still be missing.
- **Still open on macOS 26:** in long recordings, short pieces of the other person can still be missing. In our test of
  three hours it was about two minutes in all, the longest piece 8.5 seconds. Your own voice was never missing. We are
  working on it. For an important call on macOS 26, listen to the other person in the recording afterwards.
- **Windows:** on a computer that is very busy, short pieces of a recording could be missing. Recording now goes first.
- **Windows:** a microphone or headset that is pulled out during a recording no longer closes the app in a rare case.

Nothing else changed. Macs with macOS 14, 15 and 27 work as before.

**Is an older recording affected?** Play the end of an important call that was recorded on macOS 26 with version 2.3.0 or
older, and check that you still hear the other person.

## Installing

**Mac:** quit EchoLedger, open the .dmg and drag EchoLedger to Applications (Replace). macOS may say it can't check the
app: open System Settings › Privacy & Security, scroll down and click **Open Anyway**. The first start can ask for your
Mac password once, to keep you signed in: type it and click **Always Allow**.

**Windows:** run the setup file. If Windows shows "Windows protected your PC", click **More info**, then **Run anyway**.

Your recordings and settings stay.
