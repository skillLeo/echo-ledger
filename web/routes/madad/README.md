One file per card, named `<card>.api.php`, `<card>.web.php`, `<card>.relay.php` or `<card>.public.php`. The ending gives the
addresses in it their place and their locks (`App\Providers\MadadServiceProvider`). Each address also needs its flag and
its case in `tests/Feature/Madad/routes/<card>.php`. How to: `docs/MADAD_API.md`.
