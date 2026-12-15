<x-mail::message>
# The server disk is {{ $percent }}% full

{{ $used }} of {{ $total }} is used on the disk that holds the recordings. People's accounts hold {{ $accounts }} together. Add disk space, or lower the plans' storage before it fills: once it is full, nobody's recordings can be saved.

You hear about this once a day while it lasts.

<x-mail::button :url="$url">
Open the storage report
</x-mail::button>
</x-mail::message>
