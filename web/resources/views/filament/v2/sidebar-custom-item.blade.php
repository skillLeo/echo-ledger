{{--
    One rail item's part in Customize mode (filament.v2.sidebar-custom, sidebar_custom): the handle it is dragged by
    and the eye that shows or hides it, drawn only then. From the keyboard Space does what the eye does (the item says
    so), so the eye is for the pointer only.
--}}
<span class="v2-sb-grip" aria-hidden="true"><x-el.v2.icon name="grip" /></span>
<button type="button" class="v2-sb-eye" tabindex="-1" aria-hidden="true" data-sidebar-eye="{{ $key }}" title="{{ __('Show or hide :name', ['name' => $label]) }}">
    <span class="v2-sb-eye-on"><x-el.v2.icon name="eye" /></span><span class="v2-sb-eye-off"><x-el.v2.icon name="eye-off" /></span>
</button>
