# EchoLedger 2.3.4: release notes

For the GitHub release and the downloads page. Computer only (Mac and Windows). The phone app stays 2.3.0.

## Please update if you record calls on a Mac with macOS 26

This version repairs a problem in recording: the other person can be missing. It works for new recordings. It cannot bring
back what is missing in an older one.

- **What was wrong:** on macOS 26 the sound that EchoLedger gets from the Mac can break, after a very short stop or without
  any sign. You may not notice it. After that, the recording could lose the other person, fully or in small pieces. Your own
  voice was still recorded. Earlier versions noticed only some of these moments.
- **What is better now:** EchoLedger also looks for the very short stops, and for broken sound from the other person. And when
  nothing at all comes from the other person for 15 seconds, it listens a second time to find out if they are really silent.
  When it finds that their sound is missing, it opens the sound again by itself while you record.

Nothing else changed in the app. On Windows, and on Macs with another version of macOS, recording works as before.

## What we do not promise

- The other person can still be missing for some seconds, and sometimes longer.
- Do not wait for a warning. EchoLedger may not notice that the sound is gone, or it may notice it late.
- While EchoLedger opens the sound again, a moment of your own voice can be missing too.
- EchoLedger does not mark the place in the recording.

So after an important call on macOS 26, play the recording and check that you can hear the other person in all important parts.

**Is an older recording affected?** Our notes of 2.3.1 and 2.3.2 named 8.5 seconds as the longest missing piece. That test was
too easy: its sound started again every minute, and this alone could bring the other person back. In a harder test of three
hours, before this repair, the longest gap was more than eight minutes. If you recorded an important call on macOS 26 with an
older version, listen to all its important parts. A good end does not mean that the middle is complete.

## Installing

**Mac:** quit EchoLedger, open the .dmg and drag EchoLedger to Applications (Replace). Your Mac may say that it cannot check
the app: open System Settings › Privacy & Security, scroll down and click **Open Anyway**. The first start can ask for your
Mac password once, to keep you signed in: type it and click **Always Allow**.

**Windows:** run the setup file. If Windows shows "Windows protected your PC", click **More info**, then **Run anyway**.

Your recordings and settings stay.
