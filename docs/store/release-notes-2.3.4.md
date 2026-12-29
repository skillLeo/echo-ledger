# EchoLedger 2.3.4: release notes

For the GitHub release and the downloads page. Computer only (Mac and Windows). The phone app stays 2.3.0.

## Please update if you record calls on a Mac with macOS 26

This version is made to repair a mistake in recording: the other person could be missing. It works for new recordings. It
cannot bring back what is missing in an older one.

- **What was wrong:** on macOS 26 the sound that EchoLedger gets from the Mac can break, after a very short interruption or
  without any sign. You do not hear this yourself. After that the other person's sound could go missing in the recording,
  wholly or in small pieces, and stay away, while your own voice was still recorded. Earlier versions noticed only some of
  these moments.
- **What is better now:** EchoLedger also looks out for the very short interruptions, and for sound of the other person that
  comes only in pieces. And when nothing at all comes from the other person for 15 seconds, it listens a second time to find
  out whether they are really silent. When it finds that their sound is missing, it opens the sound again, by itself, during
  the recording.

Nothing else changed in the app. On Windows, and on Macs with another version of macOS, recording works as before.

## What we do not promise

- Some seconds of the other person can still be missing around such a moment, sometimes up to about 20, in rare cases some
  minutes. While the sound is opened again, a moment of your own voice can be missing too, usually a short one.
- In some cases EchoLedger may not notice that the sound is gone, or notice it late.
- EchoLedger does not mark the place in the recording.

So for an important call on macOS 26, listen to the other person in the recording afterwards.

**Is an older recording affected?** Our notes of 2.3.1 and 2.3.2 named 8.5 seconds as the longest missing piece. Later tests of
three hours on macOS 26, before this repair, had longer ones, the longest more than eight minutes. If an important call was
recorded on macOS 26 with an older version, listen to several places of it, not only to the end.

## Installing

**Mac:** quit EchoLedger, open the .dmg and drag EchoLedger to Applications (Replace). macOS may say it can't check the
app: open System Settings › Privacy & Security, scroll down and click **Open Anyway**. The first start can ask for your
Mac password once, to keep you signed in: type it and click **Always Allow**.

**Windows:** run the setup file. If Windows shows "Windows protected your PC", click **More info**, then **Run anyway**.

Your recordings and settings stay.
