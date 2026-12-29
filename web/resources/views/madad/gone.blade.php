{{--
    A link of Madad's pages that does not open: the same page for every one, whatever became of it (App\Http\Middleware\MadadPublicPage).
    Its reader is a client or another person who may never have heard of us, so it speaks their language and names nobody.
    needs_native_check: ar, ur
--}}
@php
    $words = [
        'en' => ['title' => 'This link does not open any more', 'preview' => 'It is too old, or it was taken back. Ask the person who sent it to you for a new one.'],
        'ar' => ['title' => 'هذا الرابط لم يعد يعمل', 'preview' => 'ربما انتهت مدته أو سُحب. اطلب رابطًا جديدًا من الشخص الذي أرسله إليك.'],
        'ur' => ['title' => 'یہ لنک اب نہیں کھلتا', 'preview' => 'اس کا وقت ختم ہو گیا ہے یا اسے واپس لے لیا گیا ہے۔ جس نے آپ کو یہ بھیجا تھا، اس سے نیا لنک مانگیں۔'],
    ][$language];
    $say = fn (string $key): string => $words[$key];
@endphp
<!doctype html>
<html lang="{{ $language }}" dir="{{ $language === 'en' ? 'ltr' : 'rtl' }}">
@include('agreement.head')
<body>
<div class="p">
    <main class="end">
        <div class="shut" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M10 14a4 4 0 0 0 5.7 0l3.1-3.1a4 4 0 0 0-5.7-5.7L11.5 6.8M14 10a4 4 0 0 0-5.7 0l-3.1 3.1a4 4 0 0 0 5.7 5.7l1.6-1.6M4 4l16 16"/></svg></div>
        <h1>{{ $say('title') }}</h1>
        <p class="t2">{{ $say('preview') }}</p>
    </main>
</div>
</body>
</html>
