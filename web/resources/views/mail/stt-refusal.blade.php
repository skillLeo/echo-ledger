<x-mail::message>
# Live sessions are being refused

@if ($noCredit > 0)
AssemblyAI refused {{ $noCredit }} live {{ $noCredit === 1 ? 'session' : 'sessions' }} since {{ $since }} because the account has no credit left.
Live captions, dictation and Live Assist can't start until credit is added: open the AssemblyAI dashboard, then
Workspace › Settings › Billing.
@endif
@if ($badKey > 0)
AssemblyAI refused {{ $badKey }} live {{ $badKey === 1 ? 'session' : 'sessions' }} since {{ $since }} because it does not accept the server's key.
Check the key on API Credentials in the admin console.
@endif

@if ($confirmed)
The server's own request to AssemblyAI was refused too.
@else
Only the apps reported it so far; the server's own requests to AssemblyAI have not been refused.
@endif

The last one was at {{ $lastAt }}. You get this email at most once a day while it goes on. Once it is fixed, press
"I've added credit" on the admin dashboard.

<x-mail::button :url="$billingUrl">
Open AssemblyAI
</x-mail::button>

[Open the admin dashboard]({{ $adminUrl }})
</x-mail::message>
