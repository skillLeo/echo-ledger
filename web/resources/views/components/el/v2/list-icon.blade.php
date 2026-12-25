{{--
    An icon of the shared label and project list (App\Support\IconDrawings: Tabler's outline paths from the pinned release,
    tokens/icons/labels.json) on the console's icon base, as x-el.v2.icon draws its own. Draws nothing for a name the list
    doesn't draw; its size comes from CSS (.v2-icon).
--}}
@props(['name'])
{!! \App\Support\IconDrawings::svg($name, (string) $attributes->get('class', '')) !!}
