# EchoLedger 2.4.0: release notes

For the GitHub release and the downloads page. Computer (Mac and Windows), phone (Android) and the website. The short
texts for the stores are at the end.

## Please update if you record calls on a Mac with macOS 26

This version is made to repair a mistake in recording: the other person could be missing. It works for new recordings. It
cannot bring back what is missing in an older one. If you have version 2.3.4, you already have this repair.

- **What was wrong:** on macOS 26 the sound that EchoLedger gets from the Mac can break, after a very short interruption or
  without any sign. You do not hear this yourself. After that the other person's sound could go missing in the recording,
  wholly or in small pieces, and stay away, while your own voice was still recorded. Version 2.3.2 and older noticed only
  some of these moments.
- **What is better now:** EchoLedger also looks out for the very short interruptions, and for sound of the other person that
  comes only in pieces. And when nothing at all comes from the other person for 15 seconds, it listens a second time to find
  out whether they are really silent. When it finds that their sound is missing, it opens the sound again, by itself, during
  the recording.

### What we do not promise

- Some seconds of the other person can still be missing around such a moment, sometimes up to about 20, in rare cases some
  minutes. While the sound is opened again, a moment of your own voice can be missing too, usually a short one.
- In some cases EchoLedger may not notice that the sound is gone, or notice it late.
- EchoLedger does not mark the place in the recording.

So for an important call on macOS 26, listen to the other person in the recording afterwards.

**Is an older recording affected?** Our notes of 2.3.1 and 2.3.2 named 8.5 seconds as the longest missing piece. Later tests of
three hours on macOS 26, before this repair, had longer ones, the longest more than eight minutes. If an important call was
recorded on macOS 26 with version 2.3.2 or older, listen to several places of it, not only to the end.

## Recording on a computer

- **Mac:** a Mac that is slow to open its sound no longer holds up the app. A call starts with your microphone, the other
  person is recorded as soon as the Mac gives their sound, and a note on the recording says from when. When nothing at all
  opens, EchoLedger says that nothing is recorded.
- **Mac:** when macOS takes back a permission that EchoLedger had (microphone, system audio or screen recording),
  EchoLedger says which.
- **Mac and Windows:** when your microphone delivers nothing at all while the other person is recorded, EchoLedger says that
  your voice is not recorded. A microphone that is only muted does not count.
- **Windows:** after the computer slept during a recording, the timer, the bookmarks and the captions fit the sound again.
- **Windows:** when a sign-out, a restart or an installer made EchoLedger stop a recording and is then called off,
  EchoLedger starts a new recording while your call goes on, or tells you that nothing is being recorded. What was said in
  between is missing.
- **Windows:** Stop no longer waits without end for a sound device that hangs.

## Transcripts

- **Listen again:** under a line that was not heard clearly you can play that line once more, slower. On the phone and on
  the website, and on a computer if you use the new design.
- **Restore original** on the website keeps the marks of words that are not sure.
- **Urdu that came back in Hindi letters** is heard once more as Urdu or marked as not clear, also in long calls, when you
  let EchoLedger find the language itself.

## Projects

- On the computer and the phone you can now add Excel files (.xlsx) and photos of papers to a project's files, as on the
  website already.

## Phone

- On a phone set to Urdu, the first start, the sign-in and the sign-in code scanner are in Urdu. An account made in Urdu
  stays in Urdu.
- Dictation waits a little longer for your last words before it types them.
- In a transcript each line stands on its own language's side, if you use the new design.
- **Undo** tapped in the last moment after a call now brings the recording back.

## Accounts and plans

- EchoLedger is for people of 18 and over. A new account ticks **I am 18 or older**, and the Terms and the Privacy Policy
  say the same. The student price is for students of 18 and over.
- The price page and your plan name premium engines only while one is switched on.

## Installing

**Mac:** quit EchoLedger, open the .dmg and drag EchoLedger to Applications (Replace). macOS may say it can't check the
app: open System Settings › Privacy & Security, scroll down and click **Open Anyway**. The first start can ask for your
Mac password once, to keep you signed in: type it and click **Always Allow**.

**Windows:** run the setup file. If Windows shows "Windows protected your PC", click **More info**, then **Run anyway**.

**Android:** open the new .apk and tap **Install**. It installs over 2.3.0. If your phone still has 2.2.0 or older, follow
the steps in the notes of 2.3.0 first: this version cannot install over it.

Your recordings and settings stay.

## Short texts for the stores

At most 500 characters each.

### Google Play (phone), English

```
Play a line that was not heard clearly once more, slower. Add Excel files and photos of papers to a project. On a phone set to Urdu, setup and sign-in are in Urdu. Dictation waits a little longer for your last words. Undo tapped at the last moment after a call brings the recording back. New accounts are for people of 18 and over.
```

### Google Play (phone), اردو

```
جو لائن صاف سنائی نہ دی ہو، اسے دوبارہ آہستہ سنیں۔ پروجیکٹ میں Excel فائلیں اور کاغذوں کی تصویریں بھی شامل کریں۔ اردو والے فون پر سیٹ اپ اور سائن اِن اردو میں ہیں۔ ڈکٹیشن آپ کے آخری الفاظ کا ذرا زیادہ انتظار کرتی ہے۔ کال کے بعد آخری لمحے میں دبایا گیا واپس کریں بھی ریکارڈنگ بچا لیتا ہے۔ نیا اکاؤنٹ صرف 18 سال یا اس سے زیادہ عمر والوں کے لیے ہے۔
```

### Microsoft Store (Windows), English

```
If Windows was about to close EchoLedger during a recording and then did not, it records again or says that nothing is recorded. After the computer slept, the timer fits the sound. A warning when your microphone delivers nothing. Stop no longer hangs on a stuck sound device. Add Excel files and photos of papers to a project. New accounts are for people of 18 and over.
```

### Microsoft Store (Windows), اردو

```
اگر ریکارڈنگ کے دوران Windows ایپ بند کرنے لگے اور پھر بند نہ کرے، تو EchoLedger دوبارہ ریکارڈ کرتا ہے یا بتاتا ہے کہ کچھ ریکارڈ نہیں ہو رہا۔ کمپیوٹر کے سونے کے بعد بھی ٹائمر آواز کے مطابق رہتا ہے۔ مائیکروفون سے کچھ نہ آئے تو خبردار کیا جاتا ہے۔ آواز کا آلہ اٹک جائے تو بھی ریکارڈنگ بند ہو جاتی ہے۔ پروجیکٹ میں Excel فائلیں اور کاغذوں کی تصویریں شامل کریں۔ نیا اکاؤنٹ 18 سال یا اس سے زیادہ عمر والوں کے لیے ہے۔
```
