<?php

declare(strict_types=1);

use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Clients\Pages\ListClients;
use App\Filament\Support\CommandPalette;
use App\Filament\Support\Notice;
use App\Filament\Support\ProjectArchive;
use App\Filament\Support\SettingsContext;
use App\Models\User;
use App\Services\Help\Guides;
use App\Services\InterfaceFlags;
use App\Support\PlaceNames;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Lang;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * MM-02a: with `md_people` on, the place that holds the projects is "People & projects" on the console, in English and
 * in Urdu; with it off every page says "Projects" as before. Only words change: the addresses stay. That no file writes
 * the name itself is ConsoleWordingTest's ("the name of the place that holds the projects").
 */

require_once __DIR__.'/../V2/Support/parity_world.php';

beforeEach(function () {
    $this->person = Fx::user(['name' => 'Sana Malik']);
    $this->acme = Fx::client($this->person, 'Acme');
    $this->actingAs($this->person, 'web');
    Filament::setCurrentPanel('app');
});

/** Turns the new name on for [$user] only, or off. */
function peopleAndProjects(User $user, bool $on = true): void
{
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, false, 0, [], $on ? [$user->id] : []);
    expect(PlaceNames::isNew($user))->toBe($on, 'md_people did not turn '.($on ? 'on' : 'off').': the flag must be in InterfaceFlags::SERVER_ONLY');
}

/** The console's page at [$path] for the person, in a language, as its HTML. */
function placePage(object $test, string $path, string $language = 'en'): string
{
    $prefs = is_array($test->person->console_preferences) ? $test->person->console_preferences : [];
    $prefs['shell'] = ['app_language' => $language];
    $test->person->forceFill(['console_preferences' => $prefs])->save();
    app('auth')->forgetGuards();
    SettingsContext::forget();

    return (string) $test->actingAs($test->person->fresh(), 'web')->get($path)->assertOk()->getContent();
}

/** The page's own title, its big heading. */
function placeHeading(string $html): string
{
    preg_match('~<h1[^>]*>(.*?)</h1>~s', $html, $m);

    return trim(html_entity_decode(strip_tags($m[1] ?? '')));
}

describe('the name', function () {
    it('has every line in both names, and the new one in Urdu and Arabic', function () {
        foreach (PlaceNames::LINES as $id => $line) {
            expect(array_keys($line))->toBe(['off', 'on', 'ur', 'ar'], $id)
                ->and($line['off'])->toContain('Projects')->not->toContain('People')
                ->and($line['on'])->toBe(str_replace('Projects', 'People & projects', $line['off']), $id)
                ->and($line['ur'])->toContain('لوگ اور پروجیکٹ')
                ->and($line['ar'])->toContain('الأشخاص والمشاريع');
            // A value in one language is in all of them, and no English is left in the others.
            foreach (['ur', 'ar'] as $language) {
                expect(str_contains($line[$language], ':name'))->toBe(str_contains($line['on'], ':name'), "{$id} {$language}")
                    ->and(preg_match('/[a-z]/i', str_replace(':name', '', $line[$language])))->toBe(0, "{$id} {$language}");
            }
        }
    });

    it('is today\'s, word for word, while the flag is off', function () {
        foreach (['en', 'ur'] as $language) {
            App::setLocale($language);
            foreach (PlaceNames::LINES as $id => $line) {
                expect(PlaceNames::t($id, ['name' => 'Acme']))->toBe(__($line['off'], ['name' => 'Acme']))
                    ->and(PlaceNames::key($id))->toBe($line['off']);
            }
        }
        expect(PlaceNames::t('name'))->toBe('پروجیکٹس');
    });

    it('is the new one in the console\'s language for the person it is on for, and nobody else', function () {
        peopleAndProjects($this->person);
        $other = Fx::user();

        expect(PlaceNames::t('name'))->toBe('People & projects')
            ->and(PlaceNames::t('name', user: $other))->toBe('Projects')
            ->and(PlaceNames::t('archived', ['name' => 'Acme']))->toBe('“Acme” and its subfolders are under Archived, at the end of People & projects.');
        App::setLocale('ur');
        expect(PlaceNames::t('name'))->toBe('لوگ اور پروجیکٹ')
            ->and(PlaceNames::t('archived', ['name' => 'Acme']))->toStartWith("“\u{2068}Acme\u{2069}” ")->toContain('لوگ اور پروجیکٹ')
            ->and(PlaceNames::key('name'))->toBe('People & projects');
        App::setLocale('ar');
        expect(PlaceNames::t('name'))->toBe('الأشخاص والمشاريع');

        app('auth')->forgetGuards();
        expect(PlaceNames::isNew())->toBeFalse();
    });

    it('takes the language file\'s own words as soon as it has the line', function () {
        peopleAndProjects($this->person);
        App::setLocale('ur');
        __('Projects'); // the file is read, then one line more
        Lang::addLines(['*.People & projects' => 'فائل کے الفاظ'], 'ur');

        expect(PlaceNames::t('name'))->toBe('فائل کے الفاظ');
    });
});

describe('on the console', function () {
    it('says "People" on the rail and the phone\'s bar, with the whole name for screen readers and in the tooltip', function () {
        webParityDesign(true);
        foreach (['en' => ['Projects', 'People', 'People & projects'], 'ur' => ['پروجیکٹس', 'لوگ', 'لوگ اور پروجیکٹ']] as $language => [$old, $short, $whole]) {
            peopleAndProjects($this->person, false);
            $page = placePage($this, '/app/clients', $language);
            expect($page)->toMatch('~<span class="v2-rail-label">'.$old.'~u')->toMatch('~data-bottom="projects">.*?<span>'.$old.'</span>~su');

            peopleAndProjects($this->person);
            $page = placePage($this, '/app/clients', $language);
            $both = '<span aria-hidden="true">'.$short.'</span><span class="v2-sr">'.e($whole).'</span>';
            expect($page)->toContain('<span class="v2-rail-label">'.$both)->toContain('<span>'.$both.'</span>')
                ->toMatch('~title="'.preg_quote(e($whole), '~').' \(~u');
        }
    });

    it('names the list, in Urdu too in the new design (classic speaks English only)', function (bool $v2) {
        webParityDesign($v2);
        $names = ['en' => ['Projects', 'People & projects'], ...($v2 ? ['ur' => ['پروجیکٹس', 'لوگ اور پروجیکٹ']] : [])];
        foreach ($names as $language => [$old, $new]) {
            peopleAndProjects($this->person, false);
            expect(placeHeading(placePage($this, '/app/clients', $language)))->toBe($old);

            peopleAndProjects($this->person);
            $list = placePage($this, '/app/clients', $language);
            App::setLocale($language);
            expect([ClientResource::getNavigationLabel(), ClientResource::getBreadcrumb()])->toBe([$new, $new]);
            expect(placeHeading($list))->toBe($new)
                ->and($list)->toContain(e($new))->not->toContain('&amp;amp;')
                ->and((string) preg_match('~<title>(.*?)</title>~s', $list, $m))->toBe('1')
                ->and(html_entity_decode($m[1]))->toContain($new);
        }
    })->with(['classic' => false, 'the new design' => true]);

    it('names it in the classic sidebar and in the new design\'s panel and keys', function () {
        peopleAndProjects($this->person);
        webParityDesign(false);
        expect(placePage($this, '/app'))->toMatch('~<span class="el-sb-label">\s*People &amp; projects\s*</span>~');

        webParityDesign(true);
        expect(placePage($this, '/app/clients'))->toContain('<p class="v2-panel-group-title">People &amp; projects</p>')
            ->toContain('Library, People &amp; projects, Assistant, Ask, Activity, Settings')
            ->not->toContain('Library, Projects, Assistant, Ask, Activity, Settings');
        expect(placePage($this, '/app/settings/shortcuts'))->toContain('Library, People &amp; projects, Assistant, Ask, Activity, Settings');
        expect(placePage($this, '/app/settings/shortcuts', 'ur'))->toContain('لائبریری، لوگ اور پروجیکٹ، اسسٹنٹ، پوچھیں، سرگرمی، ترتیبات');
    });

    it('is found by the new name, the old one and the words it always answered to', function () {
        $places = fn (string $words): array => collect((new CommandPalette)->getResults($words)->getCategories()['Go to'] ?? [])->map(fn ($r): string => (string) $r->title)->all();
        expect($places('projects'))->toContain('Projects')->and($places('people'))->not->toContain('People & projects');

        peopleAndProjects($this->person);
        foreach (['people', 'projects', 'project', 'clients', 'customers', 'folders'] as $words) {
            expect($places($words))->toContain('People & projects')->not->toContain('Projects');
        }
        $found = (new CommandPalette)->getResults('acme')->getCategories();
        expect($found->keys()->all())->toContain('People & projects')->not->toContain('Projects')
            ->and($found['People & projects'][0]->title)->toBe('Acme');
    });

    it('says where an archived project went by the place\'s name', function () {
        peopleAndProjects($this->person);
        ProjectArchive::toggle($this->acme);

        Notice::assertNotified(Notice::make()->title('Project archived')
            ->body('“Acme” and its subfolders are under Archived, at the end of People & projects.')->success());
    });
});

describe('in Help', function () {
    it('leaves the guide byte for byte as it is written while the flag is off', function () {
        $written = (string) file_get_contents(resource_path(Guides::PATH));
        foreach (app(Guides::class)->all() as $section) {
            expect($written)->toContain($section['title'])->toContain($section['markdown']);
        }
        $section = app(Guides::class)->find('projects-and-vocabulary');
        expect($section['title'])->toBe('Projects and vocabulary')->and($section['markdown'])->toStartWith('**Projects** (called Clients before v1.5)');
        App::setLocale('ur');
        expect(Guides::heading($section))->toBe('پروجیکٹس اور الفاظ کی فہرست');
    });

    it('says the new name in the guide\'s text and headings, at the same address, and finds it by both names', function () {
        $ids = array_column(app(Guides::class)->all(), 'id');
        peopleAndProjects($this->person);
        $guides = app(Guides::class);

        expect(array_column($guides->all(), 'id'))->toBe($ids);
        foreach ($guides->all() as $section) {
            expect($section['title'].$section['markdown'])->not->toMatch('/(?<!People & )\bProjects\b/')->not->toMatch('/\bclient files?\b/i');
        }
        $section = $guides->find('projects-and-vocabulary');
        expect($section['title'])->toBe('People & projects and vocabulary')->and($section['markdown'])->toContain('**People & projects → your project')
            ->and(array_column($guides->search('people projects vocabulary'), 'id'))->toContain('projects-and-vocabulary')
            ->and(array_column($guides->search('projects vocabulary'), 'id'))->toContain('projects-and-vocabulary');
        App::setLocale('ur');
        expect(Guides::heading($section))->toBe('لوگ اور پروجیکٹ اور الفاظ کی فہرست');

        $page = placePage($this, '/app/help?guide=projects-and-vocabulary');
        expect($page)->toContain('<strong>People &amp; projects</strong>')->not->toContain('&amp;amp;');
    });
});

it('keeps every address, with no redirect', function () {
    webParityDesign(true);
    $addresses = fn (): array => [ClientResource::getUrl('index'), ClientResource::getUrl('create'), ClientResource::getUrl('view', ['record' => $this->acme]),
        ClientResource::getUrl('edit', ['record' => $this->acme])];
    $before = $addresses();
    peopleAndProjects($this->person);

    expect($addresses())->toBe($before)->and(parse_url($before[0], PHP_URL_PATH))->toBe('/app/clients');
    foreach ([...$before, url('/app/clients?show=archived'), url('/app/clients/'.$this->acme->id.'?tab=recordings')] as $address) {
        $this->get($address)->assertOk();
    }
    Livewire::test(ListClients::class)->assertOk()->assertCanSeeTableRecords([$this->acme]);
    // The API keeps its names too.
    expect(route('filament.app.resources.clients.index', absolute: false))->toBe('/app/clients');
});
