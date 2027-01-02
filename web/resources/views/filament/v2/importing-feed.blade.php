{{-- What the server knows of this person's files on their way (OnTheWay::importing), with each drawing of the page: the group Importing beside it reads it (filament.v2.importing-script). --}}
<div hidden data-importing-feed="{{ json_encode($feed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}" @if (($feed['items'] ?? []) !== []) data-importing-over @endif wire:key="importing-feed"></div>
